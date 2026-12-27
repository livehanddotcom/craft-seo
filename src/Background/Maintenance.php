<?php

declare(strict_types=1);

namespace LiveHand\Seo\Background;

use CraftCms\Cms\Element\ElementStatuses;
use CraftCms\Cms\Shared\Models\Info;
use CraftCms\Cms\Update\Updates;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Support\Facades\Cache;
use LiveHand\Seo\Cp\BotVerification;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\FailSafe;
use LiveHand\Seo\Publishing\Purges;

/** Notices changes outside Craft, such as a deploy, and starts the background jobs. */
final class Maintenance
{
    /** Craft may still be migrating the site while these run. The next request or command compares it. */
    private const LONG_COMMANDS = ['queue:work', 'queue:listen', 'up', 'craft:up', 'migrate:migration-table', 'craft:migrate:migration-table'];

    public function handle(CommandFinished $event): void
    {
        if (app()->runningInConsole() && !app()->runningConsoleCommand(...self::LONG_COMMANDS) && self::isReady()) {
            $this->compare();
        }
    }

    /** Between a deploy and its migrations, the tables are still those of the last version. */
    public static function isReady(): bool
    {
        return FailSafe::run(static fn () => Plugin::isEnabled() && !app(Updates::class)->isUpdatePending(), false);
    }

    /** Every minute, by the scheduler. */
    public static function run(): void
    {
        if (!self::isReady()) {
            return;
        }
        // What a process which died hasn't told.
        FailSafe::run(static fn () => Purges::send());
        FailSafe::run(CheckPages::startIfDue(...));
        FailSafe::run(PublishChanges::startIfDue(...));
        FailSafe::run(SubmitIndexNow::startIfDue(...));
    }

    /** After control panel responses, at most once a minute. */
    public function catchUp(): void
    {
        if (!Cache::add('livehand-seo:catch-up', true, 60) || !self::isReady()) {
            return;
        }
        FailSafe::run(static fn () => app(BotVerification::class)->pruneIfDue());
        $this->compare();
        FailSafe::run(static fn () => app(Doctor::class)->startIfDue());
        // Craft records when its scheduler last ran.
        if (Info::fetch()->schedulerLastRanAt?->isAfter(now()->subMinutes(3))) {
            return;
        }
        // Without cron, nothing else notices that an entry's date has passed.
        FailSafe::run(static fn () => app(ElementStatuses::class)->updateScheduled());
        self::run();
    }

    private function compare(): void
    {
        FailSafe::run(static fn () => app(SiteState::class)->refreshIfChanged());
    }
}
