<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Entry\Elements\Entry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tells caches and other plugins which pages changed.
 *
 * The transaction which stores a page also records that this has to be told. So if a
 * process dies in between, the scheduler tells it, and no cache keeps the old page.
 */
final class Purges
{
    public const TABLE = 'livehandseo_purges';
    /** Clear this many pages one by one. With more, clear their whole sites. */
    public const PAGES = 200;

    /** @param array<int,list<int>> $pages Site IDs by entry ID. 0 and 0 stand for the pages without an entry. */
    public static function add(array $pages): void
    {
        $stamp = now()->utc();
        $rows = [];
        foreach ($pages as $id => $sites) {
            foreach ($sites as $site) {
                $rows[] = ['elementId' => $id, 'siteId' => $site, 'dateCreated' => $stamp];
            }
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table(self::TABLE)->insert($chunk);
        }
    }

    /**
     * @param ?list<int> $ids The entries this process has stored. Null for what a dead one left.
     * @param bool $isCleared Whether to clear caches too, and not only tell other plugins
     */
    public static function send(?array $ids = null, bool $isCleared = true): void
    {
        if ($ids === []) {
            return;
        }
        $rows = DB::table(self::TABLE)->useWritePdo()
            ->when($ids === null, static fn (Builder $query) => $query
                ->where('dateCreated', '<', now()->utc()->subSeconds(Changes::GRACE_SECONDS)))
            ->when($ids, static fn (Builder $query) => $query->whereIntegerInRaw('elementId', $ids))
            ->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return;
        }
        $pages = $rows->groupBy('elementId')->map(static fn (Collection $rows) => $rows->pluck('siteId')
            ->map(intval(...))->unique()->sort()->values()->all());
        $entries = $pages->except([0]);
        foreach ($entries->groupBy(static fn (array $sites) => implode(',', $sites), preserveKeys: true) as $group) {
            FailSafe::run(static fn () => event(new PagesChangedEvent([Entry::class => $group->keys()->all()], $group->first())));
        }
        if ($isCleared) {
            $tags = $entries->count() > self::PAGES
                ? $entries->flatten()->unique()->map(PageCache::site(...)) : $entries->keys()->map(PageCache::page(...));
            PageCache::purge([...$tags, ...($pages->has(0) ? [PageCache::page(0)] : [])]);
        }
        PageCache::send();
        // If this process dies before here, all of it is told again. That does no harm.
        foreach ($rows->pluck('id')->chunk(1000) as $chunk) {
            DB::table(self::TABLE)->whereIntegerInRaw('id', $chunk->all())->delete();
        }
    }
}
