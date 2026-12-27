<?php

declare(strict_types=1);

namespace LiveHand\Seo\Background;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LiveHand\Seo\Publishing\Changes;
use LiveHand\Seo\Publishing\Publisher;
use LiveHand\Seo\Publishing\RefreshUnavailable;

/**
 * Publishes the pages which use changed elements: after commands and jobs, after
 * changes too large for a web request, and after a request which died.
 */
final class PublishChanges extends SlicedJob
{
    private const ROWS = 200;
    private const ATTEMPTS = 3;

    protected static function isWaiting(): bool
    {
        return DB::table(Changes::TABLE)->useWritePdo()->where('availableAt', '<=', now()->utc())->exists();
    }

    protected function work(Publisher $publisher): void
    {
        $this->setProgress(1);
        $end = hrtime(true) + self::SECONDS * 1_000_000_000;
        do {
            $rows = $this->claim();
        } while ($rows->isNotEmpty() && $this->publish($publisher, $rows) && hrtime(true) < $end);
    }

    /**
     * Take the oldest rows. If this process dies, they come back after a while.
     *
     * This locks nothing, because only one of these jobs runs at a time. A locking
     * read would wait for every save which has added a row and not finished yet.
     */
    private function claim(): Collection
    {
        $now = now()->utc();
        $rows = DB::table(Changes::TABLE)->useWritePdo()->where('availableAt', '<=', $now)
            ->orderBy('id')->limit(self::ROWS)->get();
        $given = $rows->where('attempts', '>=', self::ATTEMPTS);
        if ($given->isNotEmpty()) {
            self::giveUp($given->pluck('elementId')->all());
            Changes::rows($given->pluck('id')->all(), static fn (Builder $query) => $query->delete());
            $rows = $rows->diffKeys($given)->values();
        }
        // The first one may have killed the last process. Don't let it take others with it.
        $rows = $rows->first()?->attempts > 0 ? $rows->take(1) : $rows->where('attempts', 0);
        Changes::rows($rows->pluck('id')->all(), static fn (Builder $query) => $query->update([
            'attempts' => (int)$rows->max('attempts') + 1, 'availableAt' => $now->copy()->addSeconds(Changes::GRACE_SECONDS),
        ]));
        return $rows;
    }

    private static function giveUp(array $ids): void
    {
        logger()->error('LiveHand SEO: the SEO tags of '.implode(', ', array_unique($ids)).' couldn’t be updated. The daily check tries again.');
    }

    /** @return bool Whether to go on with the next rows */
    private function publish(Publisher $publisher, Collection $rows): bool
    {
        $attempts = (int)$rows->max('attempts');
        $ids = $rows->pluck('elementId')->map(intval(...))->unique()->values()->all();
        try {
            $expand = $rows->filter(static fn ($row) => (bool)$row->expand)->pluck('elementId')->map(intval(...))->unique()->values()->all();
            $dependents = $expand ? DB::usingWritePdo(static fn () => array_values(array_diff(Changes::dependents($expand), $ids))) : [];
            if (count($dependents) > self::ROWS) {
                // Each gets a row of its own, so nothing is lost or repeated however long this takes.
                DB::transaction(static function () use ($dependents, $rows) {
                    Changes::pages($dependents);
                    Changes::rows($rows->pluck('id')->all(), static fn (Builder $query) => $query->update(['expand' => false]));
                });
                $dependents = [];
            }
            $failed = $publisher->publish([...$ids, ...$dependents]);
        } catch (RefreshUnavailable) {
            // Settings changed. The next job has the new ones.
            Changes::rows($rows->pluck('id')->all(), static fn (Builder $query) => $query->update([
                'attempts' => $attempts, 'availableAt' => now()->utc(),
            ]));
            $this->isStale = true;
            return false;
        }
        DB::transaction(static function () use ($rows, $failed, $attempts) {
            // Only the pages which failed are tried again.
            Changes::rows($rows->pluck('id')->all(), static fn (Builder $query) => $query->delete());
            Changes::pages($failed, $attempts + 1);
        });
        return true;
    }
}
