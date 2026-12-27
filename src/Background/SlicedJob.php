<?php

declare(strict_types=1);

namespace LiveHand\Seo\Background;

use CraftCms\Cms\Queue\Job;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use LiveHand\Seo\Cp\Text;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\Later;
use LiveHand\Seo\Publishing\Publisher;

/**
 * Works through what's waiting in the database, a few seconds at a time. Editors'
 * jobs get their turn in between, and there is no long run to lose. At most one is
 * queued and one is running.
 */
abstract class SlicedJob extends Job implements ShouldBeUniqueUntilProcessing
{
    protected const SECONDS = 10;

    /** A killed worker isn't an error. The next try continues from the saved position. */
    public int $tries = 5;
    public int $maxExceptions = 1;
    /** A cleared queue leaves the lock behind. Don't wait for it for long. */
    public int $uniqueFor = 600;
    /** Settings changed. Only a new job has the new ones. */
    protected bool $isStale = false;

    /** Whether there's work which shouldn't wait for the scheduler. */
    abstract protected static function isWaiting(): bool;

    /** Work for about SECONDS. */
    abstract protected function work(Publisher $publisher): void;

    protected function defaultDescription(): string
    {
        return Text::prep('Updating SEO tags');
    }

    /** Called every minute by the scheduler, and by control panel requests where cron isn't set up. */
    public static function startIfDue(): void
    {
        if (static::isWaiting()) {
            static::enqueue();
        }
    }

    public static function enqueue(): void
    {
        $job = static::class;
        Later::dispatch("livehand-seo:$job", new $job());
    }

    public function handle(Publisher $publisher): void
    {
        if (!Plugin::isEnabled()) {
            return; // The database keeps what's waiting until the plugin is back.
        }
        // A sync job can't queue itself without nesting. A command continues here. A web request
        // does one slice, and the scheduler or the next control panel request does the rest.
        $isSync = $this->job instanceof SyncJob;
        do {
            $hasWorked = Cache::lock('livehand-seo:'.static::class, 120)->get(function () use ($publisher) {
                $this->work($publisher);
                return true;
            });
            // Look again after releasing the lock. A job which came in just before found it taken.
            $isWaiting = $hasWorked && static::isWaiting();
        } while ($isWaiting && $isSync && !Later::isWeb() && !$this->isStale);
        if ($isWaiting && !$isSync) {
            static::enqueue();
        }
    }
}
