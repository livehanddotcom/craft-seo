<?php

namespace livehand\seo\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Queue;
use DateTime;
use DateTimeInterface;
use livehand\seo\db\Table;
use livehand\seo\jobs\RefreshScheduled;
use livehand\seo\Plugin;

/**
 * Pages that change later without anyone saving them: a Commerce sale that
 * starts or ends, a repeating event's next date, a future post date. Each
 * is refreshed in a minute slot shared by every page due then, by one job
 * per slot (see RefreshScheduled). A future-dated page's IndexNow ping is
 * held here until it goes live (see Sitemaps::storeRow()).
 *
 * Kept in the database: a cache clear used to lose both.
 */
class Schedule extends Component
{
    /** Pages refreshed per loop of a job. */
    public const BATCH = 200;

    /** Pages one job refreshes before handing the rest to a new one. */
    public const PER_JOB = 2000;

    /** How long after its post date a held ping is still looked for. */
    public const PING_WINDOW_SECONDS = 604800;

    private const CATCH_UP_CACHE_KEY = 'livehand-seo:schedule-catch-up';

    /**
     * The batch's schedule rows, read at once (see preload()): element and
     * site => refreshAt and pingHeld, or null when the page has no row.
     *
     * @var array<string, array{refreshAt: string|null, pingHeld: bool}|null>
     */
    private array $preloaded = [];

    /** @var array<string, true> slots known to have a row (and so a job) */
    private array $slotsQueued = [];

    /**
     * Reads the schedule rows of a batch of pages in one query, for
     * refreshAt() and takeHeldPing() while the batch is stored. An empty
     * list forgets them.
     *
     * @param list<array{int, int}> $pages element ID and site ID of each
     */
    public function preload(array $pages): void
    {
        $this->preloaded = [];
        $this->slotsQueued = [];
        if ($pages === []) {
            return;
        }
        foreach ($pages as [$elementId, $siteId]) {
            $this->preloaded["{$elementId}:{$siteId}"] = null;
        }
        $rows = (new Query())
            ->select(['elementId', 'siteId', 'refreshAt', 'pingHeld'])
            ->from(Table::SCHEDULE)
            ->where([
                'elementId' => array_values(array_unique(array_column($pages, 0))),
                'siteId' => array_values(array_unique(array_column($pages, 1))),
            ])
            ->all();
        foreach ($rows as $row) {
            $key = "{$row['elementId']}:{$row['siteId']}";
            if (array_key_exists($key, $this->preloaded)) {
                $this->preloaded[$key] = ['refreshAt' => $row['refreshAt'], 'pingHeld' => (bool)$row['pingHeld']];
            }
        }
    }

    /**
     * The page's row: preloaded when its batch was, else read.
     *
     * @return array{refreshAt: string|null, pingHeld: bool}|null
     */
    private function row(int $elementId, int $siteId): ?array
    {
        $key = "{$elementId}:{$siteId}";
        if (array_key_exists($key, $this->preloaded)) {
            return $this->preloaded[$key];
        }
        $row = (new Query())
            ->select(['refreshAt', 'pingHeld'])
            ->from(Table::SCHEDULE)
            ->where(['elementId' => $elementId, 'siteId' => $siteId])
            ->one();

        return $row ? ['refreshAt' => $row['refreshAt'], 'pingHeld' => (bool)$row['pingHeld']] : null;
    }

    /** Keeps a preloaded row in step with what was just written. */
    private function remember(int $elementId, int $siteId, ?array $row): void
    {
        $key = "{$elementId}:{$siteId}";
        if (array_key_exists($key, $this->preloaded)) {
            $this->preloaded[$key] = $row;
        }
    }

    /** Refreshes the page a minute after $at, in that minute's slot. */
    public function refreshAt(int $elementId, int $siteId, DateTimeInterface $at): void
    {
        // A minute after: Commerce's own checks include the edge itself.
        $slot = (int)(ceil(($at->getTimestamp() + 60) / 60) * 60);
        if ($slot <= time()) {
            return;
        }
        $slotDb = Db::prepareDateForDb(new DateTime('@' . $slot));
        $where = ['elementId' => $elementId, 'siteId' => $siteId];
        $current = $this->row($elementId, $siteId);
        if ($current !== null && $current['refreshAt'] === $slotDb) {
            return;
        }
        // Another page is due then: that slot's job refreshes this one too.
        $queued = isset($this->slotsQueued[$slotDb])
            || (new Query())->from(Table::SCHEDULE)->where(['refreshAt' => $slotDb])->exists();
        Db::upsert(Table::SCHEDULE, $where + ['refreshAt' => $slotDb], ['refreshAt' => $slotDb]);
        $this->remember($elementId, $siteId, ['refreshAt' => $slotDb, 'pingHeld' => $current['pingHeld'] ?? false]);
        $this->slotsQueued[$slotDb] = true;
        if (!$queued) {
            Queue::push(new RefreshScheduled(), null, $slot - time());
        }
    }

    /** Holds the page's IndexNow ping until it's live. */
    public function holdPing(int $elementId, int $siteId): void
    {
        $where = ['elementId' => $elementId, 'siteId' => $siteId];
        Db::upsert(Table::SCHEDULE, $where + ['pingHeld' => true], ['pingHeld' => true]);
        $current = $this->row($elementId, $siteId);
        $this->remember($elementId, $siteId, ['refreshAt' => $current['refreshAt'] ?? null, 'pingHeld' => true]);
    }

    /** Takes the page's held ping: true when there was one. */
    public function takeHeldPing(int $elementId, int $siteId): bool
    {
        $where = ['elementId' => $elementId, 'siteId' => $siteId];
        $row = $this->row($elementId, $siteId);
        if ($row === null || !$row['pingHeld']) {
            return false;
        }
        if ($row['refreshAt'] === null) {
            Db::delete(Table::SCHEDULE, $where);
            $this->remember($elementId, $siteId, null);
        } else {
            Db::update(Table::SCHEDULE, ['pingHeld' => false], $where);
            $this->remember($elementId, $siteId, ['refreshAt' => $row['refreshAt'], 'pingHeld' => false]);
        }

        return true;
    }

    /**
     * Forgets the held pings of pages that won't go live as planned
     * (deleted, disabled or hidden before their post date).
     *
     * @param list<int> $elementIds
     * @param int|null $siteId one site, or null for every site
     */
    public function dropPings(array $elementIds, ?int $siteId = null): void
    {
        $where = ['elementId' => $elementIds, 'pingHeld' => true] + ($siteId !== null ? ['siteId' => $siteId] : []);
        Db::delete(Table::SCHEDULE, ['and', $where, ['refreshAt' => null]]);
        Db::update(Table::SCHEDULE, ['pingHeld' => false], $where);
        foreach ($this->preloaded as $key => $row) {
            [$elementId, $rowSiteId] = array_map('intval', explode(':', $key));
            if ($row !== null && $row['pingHeld'] && in_array($elementId, $elementIds, true) && ($siteId === null || $siteId === $rowSiteId)) {
                $this->preloaded[$key] = $row['refreshAt'] !== null ? ['refreshAt' => $row['refreshAt'], 'pingHeld' => false] : null;
            }
        }
    }

    /**
     * Pages due by $now (as stored), at most $limit, oldest first. They stay due until
     * done() is called for them, so a job that dies leaves them for the
     * next one.
     *
     * @return list<array{int, int}> element ID and site ID of each
     */
    public function due(string $now, int $limit = self::BATCH): array
    {
        $rows = (new Query())
            ->select(['elementId', 'siteId'])
            ->from(Table::SCHEDULE)
            ->where(['<=', 'refreshAt', $now])
            ->orderBy(['refreshAt' => SORT_ASC, 'id' => SORT_ASC])
            ->limit($limit)
            ->all();

        return array_map(static fn(array $row): array => [(int)$row['elementId'], (int)$row['siteId']], $rows);
    }

    /**
     * Clears the refresh of pages just refreshed, unless storing them
     * scheduled a new one. A row still holding a ping keeps it (see
     * Sitemaps::storeRow()).
     *
     * @param list<array{int, int}> $pages
     * @param string $before the time they were taken at, as stored
     */
    public function done(array $pages, string $before): void
    {
        foreach (array_chunk($pages, 500) as $chunk) {
            $pairs = ['or'];
            foreach ($chunk as [$elementId, $siteId]) {
                $pairs[] = ['elementId' => $elementId, 'siteId' => $siteId];
            }
            $due = ['and', $pairs, ['<=', 'refreshAt', $before]];
            Db::delete(Table::SCHEDULE, ['and', $due, ['pingHeld' => false]]);
            Db::update(Table::SCHEDULE, ['refreshAt' => null], ['and', $due, ['pingHeld' => true]]);
        }
    }

    /**
     * Queues a run for refreshes and IndexNow notices whose job never came
     * (a cleared queue, a job that died). Called at the end of control panel
     * requests and on garbage collection; looks at most every ten minutes.
     */
    public function catchUp(): void
    {
        $cache = Craft::$app->getCache();
        if ($cache->get(self::CATCH_UP_CACHE_KEY) !== false) {
            return;
        }
        $cache->set(self::CATCH_UP_CACHE_KEY, true, 600);
        $overdue = (new Query())
            ->from(Table::SCHEDULE)
            ->where(['<', 'refreshAt', Db::prepareDateForDb(new DateTime('-10 minutes'))])
            ->exists();
        if ($overdue) {
            Queue::push(new RefreshScheduled());
        }
        Plugin::getInstance()->getIndexNow()->catchUp();
    }

    /**
     * Removes held pings nobody will take: their page went live more than
     * a week ago, or never will (disabled, deleted before its date).
     */
    public function prune(): void
    {
        Db::delete(Table::SCHEDULE, [
            'and',
            ['refreshAt' => null],
            ['<', 'dateUpdated', Db::prepareDateForDb(new DateTime('@' . (time() - self::PING_WINDOW_SECONDS)))],
        ]);
    }

    /** For tests: let catchUp() look again without waiting. */
    public function forgetCatchUp(): void
    {
        Craft::$app->getCache()->delete(self::CATCH_UP_CACHE_KEY);
    }
}
