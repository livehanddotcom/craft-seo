<?php

namespace livehand\seo\jobs;

use Craft;
use craft\base\Batchable;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\elements\db\CategoryQuery;
use craft\elements\db\ElementQuery;
use craft\elements\db\EntryQuery;
use craft\helpers\Queue;
use craft\queue\BaseBatchedJob;
use livehand\seo\helpers\ElementWindows;
use livehand\seo\helpers\Jobs;
use livehand\seo\Plugin;
use livehand\seo\services\Documents;
use livehand\seo\sources\PageSources;
use RuntimeException;

/**
 * Re-resolves many pages at once: after a defaults change (all entries of
 * one entry type, all categories of one group, or all elements of one type
 * in one site) or after a
 * plugin update (all elements of one type). Runs in batches, so
 * a large site spreads the work over several queue jobs instead of one
 * long one. Unchanged documents are skipped by hash, so only real changes
 * are written.
 *
 * Queue with queue(): a large refresh is split into parts by element ID,
 * each its own chain of jobs, so a server running several queue workers
 * shares it out. With one worker the parts run in turn, in the same time.
 */
class RefreshDocuments extends BaseBatchedJob
{
    /** @var class-string<ElementInterface> */
    public string $elementType;

    /** Limit to one site; null means every site. */
    public ?int $siteId = null;

    /** Only recovery needs to check for edits that had no save handler. */
    public bool $contentMayHaveChanged = false;

    /** Limit to entries of one entry type. */
    public ?int $entryTypeId = null;

    /** Limit to categories of one group. */
    public ?int $categoryGroupId = null;

    /** Limit to one group of a page source's elements: a Commerce product type, …. */
    public ?int $groupId = null;

    /**
     * Pages per item, about: each item is a window of elements whose pages
     * (in every site the job covers) resolve together.
     */
    private const PAGES_PER_WINDOW = 125;

    /**
     * Windows per job: about 8,000 pages, a few seconds' work. Queue workers
     * start each job in a fresh PHP process by default (Craft's queue/listen
     * and queue/run, and the control panel's runner alike): about 0.35 s
     * before any page. At 2,000 pages a job that was a third of a full
     * refresh.
     */
    public int $batchSize = 64;

    /** The last element ID done: the next batch carries on after it (see ElementWindows). */
    public int $afterId = 0;

    /** How many candidate elements there are, worked out by the first batch. */
    public ?int $candidates = null;

    /** Only elements with IDs after this one: where this part starts (see queue()). */
    public int $fromId = 0;

    /** Only elements with IDs up to this one: where this part ends; null for no end. */
    public ?int $untilId = null;

    /**
     * Pages per part, about: a part is a few dozen seconds' work, so small
     * refreshes stay one chain of jobs.
     */
    private const PAGES_PER_PART = 50000;

    /** Parts at most: more than most servers run queue workers. */
    private const MAX_PARTS = 4;

    /**
     * Queues a refresh: one chain of jobs, or for many pages up to
     * MAX_PARTS chains over ranges of element IDs. Returns the job IDs and
     * how many pages it covers (elements × sites), counted to split it.
     *
     * @param array{elementType: class-string<ElementInterface>, siteId?: ?int, entryTypeId?: ?int, categoryGroupId?: ?int, groupId?: ?int, contentMayHaveChanged?: bool, description?: string} $config
     * @return array{jobIds: list<string|null>, pages: int}
     */
    public static function queue(array $config): array
    {
        $whole = new self($config);
        $windows = new ElementWindows($whole->query(), 1);
        $elements = $windows->total();
        $pages = $elements * $whole->siteCount();
        $parts = max(1, min(self::MAX_PARTS, intdiv($pages, self::PAGES_PER_PART)));
        $bounds = $parts > 1 ? $windows->boundaries($parts) : [];

        if ($bounds === []) {
            // Not counted for the job: pages added before it starts (an
            // import right after a defaults change) would be missed, and
            // with none counted, Craft's progress divides by zero.
            return ['jobIds' => [Queue::push($whole)], 'pages' => $pages];
        }

        $description = $config['description'] ?? $whole->defaultDescription();
        $starts = [0, ...$bounds];
        $jobIds = [];
        foreach ($starts as $i => $fromId) {
            $jobIds[] = Queue::push(new self([
                ...$config,
                'fromId' => $fromId,
                'afterId' => $fromId,
                'untilId' => $bounds[$i] ?? null,
                'description' => Craft::t('livehand-seo', '{description}, part {part} of {parts}', [
                    'description' => $description,
                    'part' => $i + 1,
                    'parts' => count($starts),
                ]),
            ]));
        }

        return ['jobIds' => $jobIds, 'pages' => $pages];
    }

    /** The pages this job covers, in every site it covers, whatever their status. */
    private function query(): ElementQuery
    {
        // A window holds every language version of its elements: each
        // reuses whether the others are indexable, and they are each
        // other's "localized" (see processItem()), so that isn't loaded
        // again. A one-site refresh loads it.
        $query = $this->elementType::find()
            ->siteId($this->siteId ?? '*')
            ->status(null)
            ->uri(':notempty:')
            ->with(Plugin::getInstance()->getDocuments()->eagerLoadPaths($this->elementType, localized: $this->siteId !== null));

        if ($this->entryTypeId !== null && $query instanceof EntryQuery) {
            $query->typeId($this->entryTypeId);
        }
        if ($this->categoryGroupId !== null && $query instanceof CategoryQuery) {
            $query->groupId($this->categoryGroupId);
        }
        if ($this->groupId !== null) {
            PageSources::forElementType($this->elementType)?->restrictQuery($query, $this->groupId);
        }

        return $query;
    }

    private function siteCount(): int
    {
        return $this->siteId !== null ? 1 : max(1, count(Craft::$app->getSites()->getAllSiteIds()));
    }

    public function execute($queue): void
    {
        if (!Jobs::canRun()) {
            // See loadData(): without this the job would be done, with nothing refreshed.
            throw new RuntimeException('LiveHand SEO is disabled. Retry this job once it’s enabled.');
        }
        parent::execute($queue);
    }

    protected function loadData(): Batchable
    {
        if (!Jobs::canRun()) {
            // Craft counts the pages to describe the job, before running it
            // and after it fails: an exception here stops the whole queue run.
            return new class() implements Batchable {
                public function count(): int
                {
                    return 0;
                }

                /** @return list<mixed> */
                public function getSlice(int $offset, int $limit): iterable
                {
                    return [];
                }
            };
        }

        // Each batch runs as its own job; a long-running worker may hold
        // resolvers built from older defaults.
        Plugin::getInstance()->getDocuments()->forgetResolvers();
        Plugin::getInstance()->getDefaults()->markRefreshStarted($this->elementType, $this->siteId, $this->entryTypeId, $this->categoryGroupId, $this->groupId);

        // A window of 25 elements in five sites is 125 pages, as is one of
        // 125 elements in one site.
        $windowSize = max(1, intdiv(self::PAGES_PER_WINDOW, $this->siteCount()));
        $windows = new ElementWindows($this->query(), $windowSize, $this->afterId, $this->candidates, $this->fromId, $this->untilId);
        // Stored on the job, so the next batch (a clone) doesn't count again.
        $this->candidates = $windows->total();

        return $windows;
    }

    /** @param mixed $item a window: ['lastId' => int, 'elements' => list of elements] */
    protected function processItem(mixed $item): void
    {
        if (!is_array($item)) {
            return;
        }
        $elements = array_values(array_filter((array)($item['elements'] ?? []), static fn(mixed $e): bool => $e instanceof Element));
        if ($this->siteId === null) {
            Documents::shareLocalized($elements);
        }
        Plugin::getInstance()->getDocuments()->resolveAndStoreMany($elements, contentMayHaveChanged: $this->contentMayHaveChanged);
        $this->afterId = max($this->afterId, (int)($item['lastId'] ?? 0));
    }

    protected function afterBatch(): void
    {
        $data = $this->data();
        if ($data instanceof ElementWindows && $data->ranDry()) {
            // Done, even if elements were deleted since the count.
            $this->itemOffset = max($this->itemOffset, $this->totalItems());
        }
    }

    protected function defaultDescription(): ?string
    {
        return Jobs::describe('Updating SEO tags after a defaults change');
    }
}
