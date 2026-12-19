<?php

namespace livehand\seo\jobs;

use craft\queue\BaseJob;
use livehand\seo\helpers\Jobs;
use livehand\seo\Plugin;
use yii\queue\RetryableJobInterface;

/**
 * Checks crawler addresses by reverse DNS (see services\BotVerification).
 * Its own job, so a slow resolver never holds up a page. Queues itself
 * again while addresses are waiting.
 */
class VerifyBots extends BaseJob implements RetryableJobInterface
{
    public function execute($queue): void
    {
        $checks = Plugin::getInstance()->getBotVerification();
        if ($checks->run()) {
            $checks->queueJob(60);
        }
    }

    public function getTtr(): int
    {
        return 600;
    }

    /** An address that couldn't be checked is tried again by the next job; no retry loop. */
    public function canRetry($attempt, $error): bool
    {
        return false;
    }

    protected function defaultDescription(): ?string
    {
        return Jobs::describe('Checking search engine crawlers');
    }
}
