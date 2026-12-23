<?php

namespace livehand\seo\jobs;

use craft\queue\BaseJob;
use livehand\seo\helpers\Jobs;
use livehand\seo\Plugin;
use yii\queue\RetryableJobInterface;

/**
 * Sends one site's changed URLs to IndexNow (see services\IndexNow). Its own
 * job, so a slow or unreachable endpoint never holds up saving or resolving.
 * Without a site, it sends again what couldn't be sent before.
 */
class SubmitIndexNow extends BaseJob implements RetryableJobInterface
{
    public int $siteId = 0;

    /** @var list<string> */
    public array $urls = [];

    public function execute($queue): void
    {
        $indexNow = Plugin::getInstance()->getIndexNow();
        if ($this->siteId === 0) {
            $indexNow->submitWaiting();
        } else {
            $indexNow->submit($this->siteId, $this->urls);
        }
    }

    public function getTtr(): int
    {
        return 120;
    }

    /** What IndexNow couldn't take gets another job, later. */
    public function canRetry($attempt, $error): bool
    {
        return false;
    }

    protected function defaultDescription(): ?string
    {
        if ($this->siteId === 0) {
            return Jobs::describe('Telling search engines about changed pages again');
        }

        return Jobs::describe('Telling search engines about {count, plural, =1{1 changed page} other{# changed pages}}', ['count' => count($this->urls)]);
    }
}
