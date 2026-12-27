<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\LinkTypes\BaseElementLinkType;
use CraftCms\Cms\Http\Middleware\HandleTokenRequest;
use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LiveHand\Seo\Background\CheckPages;
use LiveHand\Seo\Background\IndexNow;
use LiveHand\Seo\Engine\Subject\Localization;

/**
 * Renders entries on all their sites at once, and stores what differs.
 *
 * Nothing is locked while rendering. Each stored page has a token, which every
 * write replaces, and a write only succeeds if the token is still the one read
 * before rendering. So if two processes publish the same entry, the slower one
 * finds out and renders it again from what is in the database by then.
 */
final class Publisher
{
    /** Pages rendered together. Enough to share their queries, few enough to keep in memory. */
    private const PAGES = 50;
    private const TRIES = 3;

    /** @var array<int,list<int>> Sites by entry ID, of the pages stored so far */
    private array $changed = [];

    /** How many entries to publish at a time. */
    public static function batchSize(): int
    {
        return max(5, intdiv(self::PAGES, max(1, app(Sites::class)->getAllSiteIds(false)->count())));
    }

    /** Not in a preview: every query then gets the draft in place of its entry. */
    public static function canPublish(): bool
    {
        return app(Elements::class)->getPlaceholderElements() === [];
    }

    /**
     * @param list<int> $ids
     * @param ?CheckPages $check The background check, which clears caches itself
     * @return list<int> The entries which couldn't be published
     */
    public function publish(array $ids, ?CheckPages $check = null): array
    {
        if (!self::canPublish()) {
            throw new RefreshUnavailable();
        }
        $publish = fn () => DB::usingWritePdo(function () use ($ids, $check) {
            $failed = [];
            try {
                foreach (array_chunk(array_values(array_unique($ids)), self::batchSize()) as $batch) {
                    foreach (count($batch) > 1 ? $this->together($batch, $check) : $batch as $id) {
                        if (!$this->alone($id, $check)) {
                            $failed[] = $id;
                        }
                    }
                }
            } finally {
                // Also for the pages which were stored before settings changed.
                [$changed, $this->changed] = [$this->changed, []];
                $check ? $check->changed($changed) : Purges::send(array_keys($changed));
            }
            return $failed;
        });

        // A job which was queued during a preview still counts as one, and Craft would show it what isn't saved yet.
        return Context::scope($publish, hidden: [HandleTokenRequest::IS_PREVIEW_KEY => false]);
    }

    /** One page of one site as it is now, for a visitor who comes before it's published. Stores nothing. */
    public function render(Entry $entry): Rendered
    {
        return Visitor::of($entry->getSite(), static fn () => self::renderNow($entry));
    }

    private static function renderNow(Entry $entry): Rendered
    {
        $id = (int)$entry->id;
        $site = (int)$entry->siteId;
        $documents = new Documents();
        $page = $documents->page($entry);
        $pages = [$site => $page];
        $siblings = app(Sites::class)->getAllSiteIds(false)->reject($site)->all();
        if ($siblings) {
            $pages += self::live([$id], $documents, $siblings)[$id] ?? [];
            ksort($pages);
        }
        $old = DB::table(Pages::TABLE)->where(['elementId' => $id, 'siteId' => $site])->first(['source', 'contentHash', 'lastModified']);
        $page->alternates = self::links($page, self::indexable($pages, $documents));

        return self::build($page, ContentHash::read([$id], [$site])->of($page), $old, $documents);
    }

    /** @return list<int> The entries to publish one by one */
    private function together(array $ids, ?CheckPages $check): array
    {
        try {
            [$pages, $errors] = $this->prepare($ids, $check);
            return [...array_keys($errors), ...$this->store($pages, $check)];
        } catch (RefreshUnavailable $error) {
            throw $error;
        } catch (\Throwable) {
            // This finds and reports the entry at fault, and publishes the others.
            return $ids;
        }
    }

    private function alone(int $id, ?CheckPages $check): bool
    {
        try {
            for ($try = 1; $try <= self::TRIES; ++$try) {
                [$pages, $errors] = $this->prepare([$id], $check);
                if ($errors) {
                    throw $errors[$id];
                }
                if (!$this->store($pages, $check)) {
                    return true;
                }
            }
        } catch (RefreshUnavailable $error) {
            throw $error;
        } catch (\Throwable $error) {
            FailSafe::report($error);
            FailSafe::run(fn () => $this->withdraw($id));
        }
        return false;
    }

    /**
     * Render, and compare with what's stored.
     *
     * @return array{array<int,list<PageWrite>>, array<int,\Throwable>} By entry ID
     */
    private function prepare(array $ids, ?CheckPages $check): array
    {
        // Read this first. If another process publishes one of these entries from
        // here on, its token no longer matches, whatever the queries below see.
        $stored = [];
        foreach (DB::table(Pages::TABLE)->whereIntegerInRaw('elementId', $ids)->get(['elementId', 'siteId', 'source', 'url',
            'indexable', 'listed', 'lastModified', 'contentHash', 'served', 'rest', 'token']) as $row) {
            $stored[$row->elementId][$row->siteId] = $row;
        }
        // Craft remembers the elements links point to for as long as a job runs.
        FailSafe::quiet(static fn () => BaseElementLinkType::forgetFetchedElements());
        $sites = app(Sites::class)->getAllSites(false)->keyBy('id');
        $siteIds = $sites->keys()->all();
        $content = ContentHash::read($ids, $siteIds);
        $documents = new Documents();
        $live = Visitor::guest(static fn () => self::live($ids, $documents, $siteIds));
        $documents->lookups->loadVideos(array_keys($live));
        $documents->lookups->loadReferences($content->elements());
        $policy = Rules::storesText() ? Rules::text() : '';
        $writes = $errors = $bySite = [];
        foreach ($ids as $id) {
            [$pages, $old] = [$live[$id] ?? [], $stored[$id] ?? []];
            $writes[$id] = array_map(PageWrite::removal(...), array_values(array_diff_key($old, $pages)));
            $indexable = count($pages) > 1 ? self::indexable($pages, $documents) : [];
            foreach (self::affected($pages, $old, $indexable, $check) as $site => $page) {
                $page->alternates = self::links($page, $indexable);
                $bySite[$site][$id] = $page;
            }
        }
        // Each site has its own language and templates, so it takes a moment to go from one to another.
        ksort($bySite);
        foreach ($bySite as $site => $pages) {
            Visitor::of($sites[$site], static function () use ($site, $pages, $stored, $content, $documents, $check, $policy, &$writes, &$errors) {
                foreach (array_diff_key($pages, $errors) as $id => $page) {
                    $old = $stored[$id][$site] ?? null;
                    try {
                        $writes[$id][] = PageWrite::of(self::build($page, $content->of($page), $old, $documents, $check !== null), $old, $policy);
                    } catch (RefreshUnavailable $error) {
                        throw $error;
                    } catch (\Throwable $error) {
                        $errors[$id] = $error;
                    }
                }
            });
        }
        return [array_diff_key($writes, $errors), $errors];
    }

    /**
     * @param list<int> $ids
     * @param list<int> $sites
     * @return array<int,array<int,Page>> Live pages by entry and site ID
     */
    private static function live(array $ids, Documents $documents, array $sites): array
    {
        $pages = [];
        $entries = collect(Entry::find()->id($ids)->siteId($sites)->all());
        // Craft loads what entries from one query have in fields together, all for the site of
        // the first one. So each entry may only know about those of its own site.
        $bySite = $entries->groupBy('siteId')->map->all();
        foreach ($entries as $entry) {
            $entry->elementQueryResult = $bySite[$entry->siteId];
            $section = $entry->getSection();
            // Craft keeps an entry's row for a while on a site its section no longer supports.
            $isSupported = $section ? isset($section->getSiteSettings()[$entry->siteId]) : Pages::isPublic($entry);
            $page = $documents->page($entry);
            if ($isSupported && Pages::isPage($entry) && $page->url()) {
                $pages[(int)$entry->id][(int)$entry->siteId] = $page;
            }
        }
        foreach (array_keys($pages) as $id) {
            ksort($pages[$id]);
        }
        return $pages;
    }

    /**
     * The versions of an entry which search engines may show. Only these link to
     * each other, and every one of them has to know about all the others.
     *
     * @param array<int,Page> $pages
     * @return array<int,Localization> By site ID
     */
    private static function indexable(array $pages, Documents $documents): array
    {
        $links = [];
        foreach ($pages as $id => $page) {
            if ($documents->isIndexable($page)) {
                $site = $page->entry->getSite();
                $links[$id] = new Localization((string)$id, $site->language, (string)$page->url(), $documents->context($site)->isXDefault());
            }
        }
        return $links;
    }

    /**
     * @param array<int,Localization> $indexable
     * @return list<Localization> The other versions, on sites of the same group
     */
    private static function links(Page $page, array $indexable): array
    {
        $group = $page->entry->getSite()->groupId;
        $sites = app(Sites::class);
        return array_values(array_filter($indexable, static fn (int $id) => $id !== (int)$page->entry->siteId
            && $sites->getSiteById($id, true)?->groupId === $group, ARRAY_FILTER_USE_KEY));
    }

    /**
     * A settings check can be for one site. Its other versions only need rendering
     * if a link between them changes.
     *
     * @return array<int,Page>
     */
    private static function affected(array $pages, array $old, array $indexable, ?CheckPages $check): array
    {
        $affected = $check ? array_filter($pages, static fn (Page $page) => $check->includes($page->entry)) : $pages;
        // If one was never stored, the others can link to it all the same.
        if (count($affected) === count($pages) || array_diff_key($pages, $old)) {
            return $pages;
        }
        $before = array_map(static fn (object $row) => $row->url, array_filter($old, static fn (object $row) => (bool)$row->indexable));
        $after = array_map(static fn (Localization $link) => $link->url, $indexable);
        ksort($before);
        return $before === $after ? $affected : $pages;
    }

    private static function build(Page $page, string $hash, ?object $old, Documents $documents, bool $isCheck = false): Rendered
    {
        $updatedAt = $page->entry->dateUpdated;
        if ($old && $old->contentHash === $hash && $old->lastModified) {
            // Saved again without a real edit. Keep the date search engines know.
            $page->changedAt = (new \DateTimeImmutable($old->lastModified, new \DateTimeZone('UTC')))->setTimezone($updatedAt->getTimezone());
        } elseif (!$isCheck && $old?->contentHash && $old->source === Pages::date($updatedAt)) {
            // Craft saves a nested entry before it changes the date of the page around it.
            $page->changedAt = new \DateTimeImmutable('now', $updatedAt->getTimezone());
        }
        $resolution = $documents->resolve($page);
        $text = Rules::storesText() ? (new Markdown($page))->build($resolution->document, $documents->defaults) : null;
        return new Rendered($page, $resolution, $hash, $text, $documents->isExcluded($page));
    }

    /**
     * @param array<int,list<PageWrite>> $writes By entry ID
     * @return list<int> The entries another process has published in the meantime
     */
    private function store(array $writes, ?CheckPages $check): array
    {
        if ($check) {
            // Most pages are the same every day. But after a change, write even if nothing
            // differs: a slower process may still be about to store what was there before it.
            $writes = array_map(static fn (array $pages) => array_values(array_filter($pages,
                static fn (PageWrite $page) => !$page->isUnchanged())), $writes);
        }
        $writes = array_filter($writes);
        // Everyone locks in the same order.
        ksort($writes);
        $known = self::known(array_merge(...array_values($writes)));
        $conflicts = [];
        while ($writes) {
            $served = array_filter(array_map(self::sites(...), $writes));
            try {
                DB::transaction(static function () use ($writes, $served, $known) {
                    BuildVersion::ensureCurrent();
                    foreach ($writes as $id => $pages) {
                        foreach ($pages as $page) {
                            if (!self::write($page, $known)) {
                                throw new Conflict($id);
                            }
                        }
                    }
                    Purges::add($served);
                }, self::TRIES);
                $this->changed = $served + $this->changed;
                break;
            } catch (Conflict $conflict) {
                $conflicts[] = $conflict->elementId;
                unset($writes[$conflict->elementId]);
            }
        }
        return $conflicts;
    }

    /** @return list<int> Sites on which visitors get something else than before */
    private static function sites(array $pages): array
    {
        return array_values(array_map(static fn (PageWrite $page) => $page->siteId,
            array_filter($pages, static fn (PageWrite $page) => $page->changesServed())));
    }

    /** @return array{findings: array<string,array<string,object>>, dependencies: array<string,list<string>>} By "entry:site" */
    private static function known(array $pages): array
    {
        $known = ['findings' => [], 'dependencies' => []];
        $ids = array_values(array_unique(array_map(static fn (PageWrite $page) => $page->elementId,
            array_filter($pages, static fn (PageWrite $page) => $page->changesRest()))));
        if ($ids) {
            foreach (DB::table('livehandseo_findings')->whereIntegerInRaw('elementId', $ids)
                ->get(['id', 'elementId', 'siteId', 'checkId', 'severity', 'evidence', 'effort', 'payload']) as $row) {
                $known['findings']["$row->elementId:$row->siteId"][$row->checkId] = $row;
            }
            foreach (DB::table('livehandseo_dependencies')->whereIntegerInRaw('elementId', $ids)->get() as $row) {
                $known['dependencies']["$row->elementId:$row->siteId"][] = $row->dependency;
            }
        }
        return $known;
    }

    /** @return bool Whether the page was still the one it was compared with */
    private static function write(PageWrite $page, array $known): bool
    {
        $key = ['elementId' => $page->elementId, 'siteId' => $page->siteId];
        // Only touch a row which exists: InnoDB locks the gap around a missing one,
        // and two unrelated entries could then wait for each other.
        $row = DB::table(Pages::TABLE)->where($key)->where('token', $page->old->token ?? null);
        $isWritten = match (true) {
            $page->isRemoval() => $row->delete(),
            $page->old !== null => $row->update($page->columns()),
            default => DB::table(Pages::TABLE)->insertOrIgnore($key + $page->columns()),
        };
        if (!$isWritten) {
            return false;
        }
        if ($page->changesRest()) {
            self::writeFindings($page, $known['findings']["$page->elementId:$page->siteId"] ?? []);
            self::writeDependencies($page, $known['dependencies']["$page->elementId:$page->siteId"] ?? []);
        }
        if ($url = $page->removedUrl()) {
            app(IndexNow::class)->pageRemoved($page->siteId, $url);
        }
        if ($url = $page->changedUrl()) {
            app(IndexNow::class)->changed($page->siteId, $page->elementId, $url);
        }
        return true;
    }

    /** @param array<string,object> $known By check ID */
    private static function writeFindings(PageWrite $page, array $known): void
    {
        $stamp = now()->utc();
        $table = 'livehandseo_findings';
        foreach (array_diff_key($known, $page->findings) as $row) {
            DB::table($table)->where('id', $row->id)->delete();
        }
        foreach ($page->findings as $check => $finding) {
            $old = $known[$check] ?? null;
            if (!$old) {
                DB::table($table)->insert($finding + ['elementId' => $page->elementId, 'siteId' => $page->siteId, 'checkId' => $check,
                    'detectedAt' => $stamp, 'dateCreated' => $stamp, 'dateUpdated' => $stamp, 'uid' => (string)Str::uuid()]);
            } elseif (self::comparable($finding) !== self::comparable((array)$old)) {
                DB::table($table)->where('id', $old->id)->update($finding + ['dateUpdated' => $stamp]);
            }
        }
    }

    private static function comparable(array $finding): array
    {
        // MySQL reorders the keys of a JSON column.
        return [$finding['severity'], $finding['evidence'], $finding['effort'],
            self::sorted(json_decode((string)$finding['payload'], true))];
    }

    private static function sorted(mixed $value): mixed
    {
        if (is_array($value)) {
            $value = array_map(self::sorted(...), $value);
            if (!array_is_list($value)) {
                ksort($value);
            }
        }
        return $value;
    }

    /** @param list<string> $known */
    private static function writeDependencies(PageWrite $page, array $known): void
    {
        $key = ['elementId' => $page->elementId, 'siteId' => $page->siteId];
        foreach (array_diff($known, $page->dependencies) as $dependency) {
            DB::table('livehandseo_dependencies')->where($key + ['dependency' => $dependency])->delete();
        }
        $new = array_map(static fn (string $dependency) => $key + ['dependency' => $dependency], array_diff($page->dependencies, $known));
        foreach (array_chunk($new, 500) as $rows) {
            DB::table('livehandseo_dependencies')->insertOrIgnore($rows);
        }
    }

    /**
     * An entry which can't be rendered keeps its stored pages. But the sitemaps and
     * other lists mustn't offer one which was moved, unpublished or hidden.
     */
    private function withdraw(int $id): void
    {
        $documents = new Documents();
        $stored = DB::table(Pages::TABLE)->where('elementId', $id)
            ->get(['elementId', 'siteId', 'source', 'url', 'indexable', 'listed', 'contentHash', 'served', 'rest', 'token']);
        $live = self::live([$id], $documents, app(Sites::class)->getAllSiteIds(false)->all())[$id] ?? [];
        $removed = $hidden = [];
        foreach ($stored as $row) {
            $page = $live[$row->siteId] ?? null;
            if (!$page) {
                $removed[] = PageWrite::removal($row);
            } elseif (($row->listed || $row->indexable) && ($row->url !== $page->url()
                || !$documents->isIndexable($page) || $documents->isExcluded($page))) {
                $hidden[] = $row;
            }
        }
        if (!$removed && !$hidden) {
            return;
        }
        $known = self::known($removed);
        $sites = array_map(intval(...), array_column([...$removed, ...$hidden], 'siteId'));
        DB::transaction(static function () use ($id, $removed, $hidden, $known, $sites) {
            foreach ($removed as $page) {
                self::write($page, $known);
            }
            foreach ($hidden as $row) {
                // Without these the next try writes every column again.
                $isHidden = DB::table(Pages::TABLE)->where(['elementId' => $row->elementId, 'siteId' => $row->siteId, 'token' => $row->token])
                    ->update(array_fill_keys(['source', 'policy', 'served', 'rest', 'sitemap', 'text'], null)
                        + ['indexable' => false, 'listed' => false, 'token' => random_int(1, PHP_INT_MAX)]);
                if ($isHidden && $row->listed) {
                    app(IndexNow::class)->pageRemoved((int)$row->siteId, $row->url);
                }
            }
            Purges::add([$id => $sites]);
        }, self::TRIES);
        $this->changed[$id] = $sites;
    }
}
