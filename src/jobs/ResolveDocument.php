<?php

namespace livehand\seo\jobs;

use Craft;
use craft\queue\BaseJob;
use livehand\seo\helpers\Jobs;

/**
 * Re-resolves and stores the SEO document for one element in one site.
 *
 * Kept so jobs queued by earlier versions still run; saves now queue
 * ResolveDocuments, one job for every page a request changed, and
 * scheduled refreshes RefreshScheduled.
 */
class ResolveDocument extends BaseJob
{
    public int $elementId;
    public int $siteId;

    public function execute($queue): void
    {
        $plugin = Jobs::plugin();
        $documents = $plugin->getDocuments();
        // From here on, a new change must queue it again, even in this process.
        $documents->markStarted($this->elementId, $this->siteId);

        $element = Craft::$app->getElements()->getElementById($this->elementId, null, $this->siteId);
        if ($element === null) {
            return; // deleted since it was queued
        }

        $documents->forgetResolvers(); // a long-running worker may hold stale defaults
        // A page going live sends its held IndexNow ping (Sitemaps::storeRow()).
        $plugin->getIndexNow()->collecting(fn() => $documents->resolveAndStore($element));
    }

    protected function defaultDescription(): ?string
    {
        return Jobs::describe('Updating SEO tags');
    }
}
