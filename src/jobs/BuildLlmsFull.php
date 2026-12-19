<?php

namespace livehand\seo\jobs;

use Craft;
use craft\queue\BaseJob;
use livehand\seo\helpers\Jobs;
use livehand\seo\Plugin;
use yii\queue\RetryableJobInterface;

/**
 * Rebuilds a site's llms-full.txt after its pages changed, so no visitor
 * waits for it: until it's done, the previous file is served (see
 * services\Llms::llmsFullTxt()).
 */
class BuildLlmsFull extends BaseJob implements RetryableJobInterface
{
    public int $siteId;

    public function execute($queue): void
    {
        $site = Craft::$app->getSites()->getSiteById($this->siteId);
        Plugin::getInstance()->getLlms()->rebuildFull($this->siteId, $site);
    }

    public function getTtr(): int
    {
        return 900;
    }

    /** The next request that finds the file out of date queues another. */
    public function canRetry($attempt, $error): bool
    {
        return false;
    }

    protected function defaultDescription(): ?string
    {
        return Jobs::describe('Updating llms-full.txt');
    }
}
