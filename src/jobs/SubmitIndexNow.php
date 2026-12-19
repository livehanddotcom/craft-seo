<?php

namespace livehand\seo\jobs;

use craft\queue\BaseJob;
use livehand\seo\helpers\Jobs;
use livehand\seo\Plugin;
use yii\queue\RetryableJobInterface;

/**
 * Sends one site's changed URLs to IndexNow (see services\IndexNow). Its own
 * job, so a slow or unreachable endpoint never holds up saving or resolving.
 */
class SubmitIndexNow extends BaseJob implements RetryableJobInterface
{
    public int $siteId;

    /** @var list<string> */
    public array $urls = [];

    public function execute($queue): void
    {
        Plugin::getInstance()->getIndexNow()->submit($this->siteId, $this->urls);
    }

    public function getTtr(): int
    {
        return 120;
    }

    /** A failure is logged and the next change sends again; no retry loop. */
    public function canRetry($attempt, $error): bool
    {
        return false;
    }

    protected function defaultDescription(): ?string
    {
        return Jobs::describe('Telling search engines about {count, plural, =1{1 changed page} other{# changed pages}}', ['count' => count($this->urls)]);
    }
}
