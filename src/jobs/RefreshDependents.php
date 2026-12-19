<?php

namespace livehand\seo\jobs;

use craft\db\Query;
use craft\helpers\Queue;
use craft\queue\BaseJob;
use livehand\seo\db\Table;
use livehand\seo\helpers\Jobs;
use livehand\seo\Plugin;

/**
 * Refreshes the pages that show something that changed (a parent page
 * many pages have in their breadcrumbs, an image), when there are too many
 * to queue from the request that changed it (see Dependencies::flush()).
 * Walks them in ID order, a window at a time; their own content didn't
 * change, so it isn't read again. Hands what's left to a job of its own
 * after PAGES_PER_JOB pages, so no job runs for long.
 */
class RefreshDependents extends BaseJob
{
    private const WINDOW = 100;
    private const PAGES_PER_JOB = 2000;

    /** @var list<string> dependency keys (see Dependencies) */
    public array $keys = [];

    /** The last page done: element ID and site ID. */
    public int $afterElementId = 0;
    public int $afterSiteId = 0;

    public function execute($queue): void
    {
        $documents = Plugin::getInstance()->getDocuments();
        $documents->forgetResolvers();
        $done = 0;
        while ($done < self::PAGES_PER_JOB) {
            $rows = (new Query())
                ->select(['elementId', 'siteId'])
                ->distinct()
                ->from(Table::DEPENDENCIES)
                ->where(['dependency' => $this->keys])
                ->andWhere(['or',
                    ['>', 'elementId', $this->afterElementId],
                    ['and', ['elementId' => $this->afterElementId], ['>', 'siteId', $this->afterSiteId]],
                ])
                ->orderBy(['elementId' => SORT_ASC, 'siteId' => SORT_ASC])
                ->limit(self::WINDOW)
                ->all();
            if ($rows === []) {
                return;
            }
            $pages = array_map(static fn(array $row): array => [(int)$row['elementId'], (int)$row['siteId']], $rows);
            Plugin::getInstance()->getIndexNow()->collecting(
                fn() => $documents->resolveAndStoreMany($documents->findPages($pages), false),
            );
            [$this->afterElementId, $this->afterSiteId] = end($pages);
            $done += count($pages);
            $this->setProgress($queue, min(0.99, $done / self::PAGES_PER_JOB));
        }

        // More to do: the rest in a job of its own.
        Queue::push(new self(['keys' => $this->keys, 'afterElementId' => $this->afterElementId, 'afterSiteId' => $this->afterSiteId]));
    }

    protected function defaultDescription(): ?string
    {
        return Jobs::describe('Updating SEO tags of pages that show a changed page or image');
    }
}
