<?php

declare(strict_types=1);

namespace LiveHand\Seo\Background;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Entry\Elements\Entry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\BuildVersion;
use LiveHand\Seo\Publishing\Changes;
use LiveHand\Seo\Publishing\Later;
use LiveHand\Seo\Publishing\PageCache;
use LiveHand\Seo\Publishing\Pages;
use LiveHand\Seo\Publishing\Publisher;
use LiveHand\Seo\Publishing\Purges;
use LiveHand\Seo\Publishing\RefreshUnavailable;

/**
 * Publishes pages in the background: after a settings change, after a change
 * Craft can't trace to a page, and all of them once a day. Each page is
 * rendered and compared with its stored output, so an unchanged page writes
 * and purges nothing. No list of triggers has to be complete.
 *
 * One state row holds the position. A change during a run joins it and goes
 * round again.
 */
final class CheckPages extends SlicedJob
{
    private const STATE = 'check';
    private const INTERVAL_HOURS = 24;
    /** If more pages than this fail, it's not worth trying each of them again today. */
    private const RETRIES = 100;
    /**
     * `last` is when the last run over all pages started. The rest describes the current
     * run. `purge` has the sites to clear at its end.
     */
    private const IDLE = ['last' => 0, 'started' => 0, 'at' => null, 'stop' => null, 'again' => null, 'urgent' => false,
        'scopes' => [], 'purge' => [], 'changed' => 0, 'failed' => 0, 'tries' => 0];

    private array $scopes = [];
    /** @var array<int,list<int>> Sites by entry ID, of the pages this job has changed */
    private array $changed = [];

    public function __construct()
    {
        parent::__construct();
        $this->onQueue(Cms::config()->queue->lowPriorityName);
    }

    /**
     * Check pages now. Scopes are [site UID, type UID, section UID], and none means all pages.
     *
     * @param list<array<int,?string>> $scopes
     * @param list<int> $purge Sites to clear at the end, even if no stored page changes.
     */
    public static function start(array $scopes = [], array $purge = []): void
    {
        if (!Plugin::isEnabled()) {
            return; // It checks all pages when it's back.
        }
        DB::transaction(static function () use ($scopes, $purge) {
            self::insertState();
            $state = self::decode(self::row(lock: true));
            $purge = self::union($state['purge'], $purge);
            if ($state['urgent']) {
                // Finish this lap, then return to the current position.
                $state['again'] = $state['at'];
                $state['stop'] = null;
                $state['scopes'] = $scopes && $state['scopes'] ? self::union($state['scopes'], $scopes) : [];
            } else {
                // Frequent changes must not keep restarting the daily check, so do its work now.
                $state = ['at' => 0, 'started' => time(), 'urgent' => true, 'scopes' => $state['at'] === null ? $scopes : [],
                    'last' => $state['last']] + self::IDLE;
            }
            // A new token discards the position of a job which is using older settings.
            self::save(['purge' => $purge] + $state, null, (string)Str::uuid());
            // Pages without an entry aren't stored, so theirs are out of date already.
            Purges::add([0 => [0]]);
        }, 3);
        DB::afterCommit(static function () {
            Later::run('livehand-seo:purges', static fn () => Purges::send([0]));
            self::enqueue();
        });
    }

    private static function union(array ...$lists): array
    {
        return array_values(array_unique(array_merge(...$lists), SORT_REGULAR));
    }

    #[\Override]
    public static function startIfDue(): void
    {
        if (self::isDue(self::decode(self::row()))) {
            self::enqueue();
        }
    }

    /** Whether a change is still being worked through. */
    #[\Override]
    public static function isWaiting(): bool
    {
        $state = self::decode(self::row());
        return $state['urgent'] && $state['at'] !== null;
    }

    protected function work(Publisher $publisher): void
    {
        $token = (string)Str::uuid();
        try {
            $state = $this->takeOver($token);
        } catch (RefreshUnavailable) {
            $this->isStale = true;
            return;
        }
        if (!$state) {
            return;
        }
        $this->scopes = $state['scopes'];
        // The last jobs died around here. Move past each page before rendering it.
        $isUnsafe = $state['tries'] >= 2;
        $end = hrtime(true) + self::SECONDS * 1_000_000_000;
        $isDone = false;
        $this->setProgress($this->progress($state['at']));
        try {
            while (!$isDone && hrtime(true) < $end) {
                $ids = $this->next($state, $isUnsafe ? 1 : Publisher::batchSize());
                if ($ids) {
                    if ($isUnsafe) {
                        self::save(['at' => $ids[0], 'tries' => $state['tries'] + 1] + $state, $token);
                    }
                    $failed = array_slice($publisher->publish($ids, $this), 0, self::RETRIES - $state['failed']);
                    $state['failed'] += count($failed);
                    Changes::pages($failed, 1);
                    $state['at'] = end($ids);
                } elseif ($state['again'] !== null) {
                    // Go round for the pages before the last change.
                    $state = ['at' => 0, 'stop' => $state['again'], 'again' => null] + $state;
                } else {
                    $isDone = true;
                }
            }
        } catch (RefreshUnavailable) {
            // Settings changed. The next job continues from here with the new ones.
            $this->isStale = true;
        }
        $state['changed'] += count($this->changed);
        $isLarge = $state['changed'] > Purges::PAGES;
        if ($isLarge) {
            // Clear their sites once, at the end. And don't wait for one job a minute.
            $state['purge'] = self::union($state['purge'], ...$this->changed);
            $state['urgent'] = true;
        }
        $isSaved = self::save(['tries' => 0] + $state, $token);
        Purges::send(array_keys($this->changed), isCleared: !$isLarge || !$isSaved);
        if ($isDone && $isSaved) {
            PageCache::purge(array_map(PageCache::site(...), $state['purge']));
            PageCache::send();
            self::save(['last' => $state['scopes'] ? $state['last'] : $state['started']] + self::IDLE, $token);
        }
    }

    /**
     * Take the position from the last job. If that one is still running, it can't save any more.
     *
     * @return ?array The state, or null if there's nothing to do
     */
    private function takeOver(string $token): ?array
    {
        return DB::transaction(static function () use ($token) {
            self::insertState();
            $state = self::decode($row = self::row(lock: true));
            if (!self::isDue($state)) {
                return null;
            }
            // With settings from before a change, every page would still look right.
            BuildVersion::ensureCurrent();
            if ($state['at'] === null) {
                $state = ['at' => 0, 'started' => time()] + $state;
            }
            self::save(['tries' => $state['tries'] + 1] + $state, $row->uid, $token);
            return $state;
        });
    }

    /** @return list<int> The next entries which have an address or a stored page */
    private function next(array $state, int $limit): array
    {
        $entries = DB::table('entries as n')->join('elements as e', 'e.id', '=', 'n.id')
            ->whereNull(['e.dateDeleted', 'e.draftId', 'e.revisionId'])->where('n.id', '>', $state['at'])
            ->where(static fn (Builder $query) => $query
                ->whereExists(static fn (Builder $sites) => $sites->from('elements_sites as s')->whereColumn('s.elementId', 'n.id')->whereNotNull('s.uri'))
                ->orWhereExists(static fn (Builder $pages) => $pages->from(Pages::TABLE.' as p')->whereColumn('p.elementId', 'n.id')))
            ->when($state['stop'] !== null, static fn (Builder $query) => $query->where('n.id', '<=', $state['stop']));
        if ($this->scopes) {
            $entries->where(function (Builder $query) {
                foreach ($this->scopes as $filter) {
                    [$site, $type, $section] = $filter + [null, null, null];
                    $query->orWhere(static function (Builder $scope) use ($site, $type, $section) {
                        if ($site !== null) {
                            $scope->whereIn('n.id', DB::table('elements_sites as s')->join('sites', 'sites.id', '=', 's.siteId')
                                ->where('sites.uid', $site)->select('s.elementId'));
                        }
                        if ($type !== null) {
                            $scope->whereIn('n.typeId', DB::table('entrytypes')->where('uid', $type)->select('id'));
                        }
                        if ($section !== null) {
                            $scope->whereIn('n.sectionId', DB::table('sections')->where('uid', $section)->select('id'));
                        }
                    });
                }
            });
        }
        $ids = $entries->orderBy('n.id')->limit($limit)->pluck('n.id');
        if (!$this->scopes) {
            // Pages of entries which are gone.
            $ids = $ids->merge(DB::table(Pages::TABLE)->where('elementId', '>', $state['at'])
                ->when($state['stop'] !== null, static fn (Builder $query) => $query->where('elementId', '<=', $state['stop']))
                ->orderBy('elementId')->distinct()->limit($limit)->pluck('elementId'))->unique()->sort()->take($limit);
        }
        return $ids->map(intval(...))->values()->all();
    }

    /** Whether this translation needs rendering, or only another one of the same entry. */
    public function includes(Entry $entry): bool
    {
        foreach ($this->scopes as $filter) {
            [$site, $type, $section] = $filter + [null, null, null];
            if ((!$site || $site === $entry->getSite()->uid)
                && (!$type || $type === $entry->getType()->uid)
                && (!$section || $section === $entry->getSection()?->uid)) {
                return true;
            }
        }
        return !$this->scopes;
    }

    /** @param array<int,list<int>> $pages Sites by entry ID */
    public function changed(array $pages): void
    {
        $this->changed = $pages + $this->changed;
    }

    private function progress(int $at): int
    {
        return min(99, max(1, (int)(100 * $at / max(1, (int)DB::table('entries')->max('id')))));
    }

    private static function isDue(array $state): bool
    {
        return $state['at'] !== null || $state['last'] <= time() - self::INTERVAL_HOURS * 3600;
    }

    private static function row(bool $lock = false): ?object
    {
        return DB::table('livehandseo_state')->useWritePdo()->where('name', self::STATE)
            ->when($lock, static fn (Builder $query) => $query->lockForUpdate())->first();
    }

    private static function decode(?object $row): array
    {
        return ($row ? json_decode($row->value, true, flags: JSON_THROW_ON_ERROR) : []) + self::IDLE;
    }

    /** Save only if no other job or change replaced the token. */
    private static function save(array $state, ?string $token, ?string $newToken = null): bool
    {
        return DB::table('livehandseo_state')->where('name', self::STATE)
            ->when($token, static fn (Builder $query) => $query->where('uid', $token))
            ->update(['value' => json_encode($state, JSON_THROW_ON_ERROR), 'dateUpdated' => now()->utc()]
                + ($newToken ? ['uid' => $newToken] : [])) > 0;
    }

    private static function insertState(): void
    {
        $stamp = now()->utc();
        DB::table('livehandseo_state')->insertOrIgnore(['name' => self::STATE, 'value' => json_encode(self::IDLE, JSON_THROW_ON_ERROR),
            'uid' => (string)Str::uuid(), 'dateCreated' => $stamp, 'dateUpdated' => $stamp]);
    }
}
