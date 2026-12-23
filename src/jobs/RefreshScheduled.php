<?php

namespace livehand\seo\jobs;

use Craft;
use craft\helpers\Db;
use craft\helpers\Queue;
use craft\queue\BaseJob;
use DateTime;
use livehand\seo\helpers\Jobs;
use livehand\seo\Plugin;
use livehand\seo\services\Schedule;
use Throwable;

/**
 * Refreshes every page due now (see services\Schedule): a sale started or
 * ended, a page reached its post date. One job per minute slot, however
 * many pages share it; pages left over by a lost job are picked up too.
 *
 * A page stays due until it's been refreshed, so a job that dies leaves its
 * pages for the next. One job refreshes at most Schedule::PER_JOB pages and
 * queues another for the rest; jobs run one at a time.
 */
class RefreshScheduled extends BaseJob
{
    private const MUTEX = 'livehand-seo:refresh-scheduled';

    public function execute($queue): void
    {
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire(self::MUTEX)) {
            // Another job is refreshing: it takes what's due now, and this
            // one looks again in a minute for anything it missed.
            Queue::push(new self(), null, 60);

            return;
        }
        try {
            $this->refresh();
        } finally {
            $mutex->release(self::MUTEX);
        }
    }

    private function refresh(): void
    {
        $plugin = Plugin::getInstance();
        $documents = $plugin->getDocuments();
        $schedule = $plugin->getSchedule();
        $refreshed = 0;
        while (true) {
            $before = Db::prepareDateForDb(new DateTime());
            $pages = $schedule->due($before);
            if ($pages === []) {
                return;
            }
            // Fresh defaults each loop, and no memory carried between them.
            $documents->forgetResolvers();
            // A page going live sends its held IndexNow ping (Sitemaps::storeRow()).
            // Pages fail one at a time inside resolveAndStoreMany(); this
            // catches what fails for the whole batch (loading the pages, the
            // final write), so one bad batch can't block every later job.
            try {
                $plugin->getIndexNow()->collecting(static function() use ($plugin, $documents, $pages): void {
                    $elements = $documents->findPages($pages);
                    $documents->resolveAndStoreMany($elements);
                    // A page isn't mentioned on others (breadcrumbs, links)
                    // before visitors can open it, so those follow now.
                    foreach ($elements as $element) {
                        $plugin->getDependencies()->handleChanged($element);
                    }
                });
            } catch (Throwable $e) {
                Craft::error('Scheduled SEO refresh failed for a batch of ' . count($pages) . ' pages: ' . $e->getMessage(), 'livehand-seo');
                Craft::$app->getErrorHandler()->logException($e);
            }
            // Pages that couldn't be found or stored are cleared too: they'd
            // otherwise be taken again forever.
            $schedule->done($pages, $before);
            $refreshed += count($pages);
            if ($refreshed >= Schedule::PER_JOB) {
                Queue::push(new self());

                return;
            }
        }
    }

    protected function defaultDescription(): ?string
    {
        return Jobs::describe('Updating SEO tags for scheduled changes');
    }
}
