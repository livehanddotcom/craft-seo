<?php

namespace livehand\seo\jobs;

use craft\queue\BaseJob;
use livehand\seo\helpers\Jobs;
use livehand\seo\Plugin;

/**
 * Re-resolves and stores the SEO documents of pages that changed: every
 * element and site one request saved (see Documents::enqueue()), in one
 * job. The pages are loaded together, with what they show, and what's
 * stored for them is read in a few queries rather than a few per page.
 */
class ResolveDocuments extends BaseJob
{
    /** @var list<array{int, int}> element ID and site ID of each page */
    public array $pages = [];

    public function execute($queue): void
    {
        $documents = Plugin::getInstance()->getDocuments();
        // From here on, a new change must queue a page again, even in this process.
        foreach ($this->pages as [$elementId, $siteId]) {
            $documents->markStarted((int)$elementId, (int)$siteId);
        }
        $elementIds = array_values(array_unique(array_map(static fn(array $page): int => (int)$page[0], $this->pages)));

        $documents->forgetResolvers(); // a long-running worker may hold stale defaults
        // Pages deleted since they were queued aren't found, and are skipped.
        // Saved pages: what changed is sent to IndexNow.
        Plugin::getInstance()->getIndexNow()->collecting(
            function() use ($documents, $elementIds): void {
                $documents->forgetWithoutUrl($elementIds);
                $documents->resolveAndStoreMany($documents->findPages($this->pages));
            },
        );
    }

    protected function defaultDescription(): ?string
    {
        return count($this->pages) === 1
            ? Jobs::describe('Updating SEO tags')
            : Jobs::describe('Updating SEO tags for {count} pages', ['count' => count($this->pages)]);
    }
}
