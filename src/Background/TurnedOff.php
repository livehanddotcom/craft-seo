<?php

declare(strict_types=1);

namespace LiveHand\Seo\Background;

use CraftCms\Cms\Plugin\Events\PluginUninstalled;
use CraftCms\Cms\ProjectConfig\Events\ConfigEvent;
use CraftCms\Cms\Queue\JobProgress;
use Illuminate\Bus\UniqueLock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LiveHand\Seo\Cp\BotVerification;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\FailSafe;
use LiveHand\Seo\Publishing\Later;

/**
 * Cleans up when the plugin is disabled or uninstalled: in the control panel, by a command
 * or by a deploy, which Craft announces only as a change to the project config.
 */
final class TurnedOff
{
    public function handle(ConfigEvent|PluginUninstalled $event): void
    {
        $isOff = $event instanceof PluginUninstalled ? $event->plugin instanceof Plugin : match ($event->path) {
            'plugins.livehand-seo' => empty($event->newValue['enabled']),
            'plugins.livehand-seo.enabled' => !$event->newValue,
            default => false,
        };
        if ($isOff) {
            // At the end, because this request or command can still queue some.
            Later::run('livehand-seo:turned-off', self::cleanUp(...));
        }
    }

    private static function cleanUp(): void
    {
        FailSafe::run(self::removeJobs(...));
        // After uninstalling, our tables are gone.
        if (Schema::hasTable('livehandseo_state')) {
            // Edits don't reach the plugin now, so it checks every page when it's back.
            FailSafe::run(static fn () => DB::table('livehandseo_state')->where('name', 'sites')->delete());
            FailSafe::run(static fn () => app(BotVerification::class)->abandonPending());
        }
    }

    /**
     * Our waiting and failed jobs. Craft would still run them, and without our package they fail.
     * Only the database can be searched. In other queues they stop when it's their turn.
     */
    private static function removeJobs(): void
    {
        $queue = config('queue.connections.'.config('queue.default'));
        $failed = config('queue.failed');
        if (($queue['driver'] ?? null) === 'database') {
            self::remove($queue['connection'] ?? null, $queue['table']);
        }
        if (str_starts_with($failed['driver'] ?? '', 'database')) {
            self::remove($failed['database'] ?? null, $failed['table']);
        }
        foreach ([CheckPages::class, PublishChanges::class, SubmitIndexNow::class] as $class) {
            app(UniqueLock::class)->release(new $class());
        }
        Cache::forget(Doctor::JOB_CACHE_KEY);
    }

    private static function remove(?string $connection, string $name): void
    {
        $table = static fn (): Builder => DB::connection($connection)->table($name);
        // Databases disagree about backslashes here. This only keeps other jobs out of memory.
        foreach ($table()->select(['id', 'payload'])->where('payload', 'like', '%LiveHand%Seo%')->lazyById(100) as $row) {
            $job = json_decode($row->payload, true);
            if (str_starts_with($job['data']['commandName'] ?? '', 'LiveHand\Seo\\')) {
                $table()->where('id', $row->id)->delete();
                app(JobProgress::class)->cancel($job['uuid']);
            }
        }
    }
}
