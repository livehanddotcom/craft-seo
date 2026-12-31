<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateResolver;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LiveHand\Seo\Background\IndexNow;
use LiveHand\Seo\Background\PublishChanges;
use LiveHand\Seo\Engine\Sitemap\SitemapPolicy;
use LiveHand\Seo\Engine\Sitemap\SitemapRow;
use LiveHand\Seo\Engine\Subject\Overrides;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Redirects\NotFoundLog;

/**
 * Pages without an entry: templates which answer at an address of their own, such as the
 * list of a blog's articles.
 *
 * Which of them belong in search, only people know: a cart and a thank-you page are
 * templates too. So the plugin notes the ones somebody visits (see Visits), and people list
 * those which do. A listed page is in the sitemap, in the checks and in the breadcrumbs of
 * the pages below it, and can have the values that an entry has in its SEO field.
 *
 * What the page's template says itself (seo.set(), a <title> of its own) stays on the page.
 * The screen shows which values those are.
 */
final class PageList
{
    public const TABLE = 'livehandseo_template_pages';
    public const PAGE_SIZE = 50;

    /** What a value which the template sets itself makes pointless to check */
    private const CHECKS_OF_OWN = [
        'title' => 'title.',
        'description' => 'description.',
        'canonical' => 'canonical.',
        'noindex' => 'robots.noindex',
        'ogImageRef' => 'social-image.',
    ];

    // Reading ----------------------------------------------------------------

    /**
     * The listed pages of a site, of several, or of all.
     *
     * @param int|list<int>|null $siteId
     * @return list<TemplatePage>
     */
    public static function listed(int|array|null $siteId = null): array
    {
        return Feature::TemplatePages->enabled() ? self::pages(self::query()->where('state', TemplatePage::LISTED)
            ->when($siteId !== null, static fn (Builder $query) => $query->whereIntegerInRaw('siteId', (array)$siteId))
            ->orderBy('siteId')->orderBy('uri')) : [];
    }

    /**
     * The listed pages people can find: not hidden by their template, and without an entry
     * which has their address by now.
     *
     * @param int|list<int>|null $siteId
     * @return list<TemplatePage>
     */
    public static function findable(int|array|null $siteId = null): array
    {
        return self::withoutHidden(self::listed($siteId));
    }

    /**
     * @param list<TemplatePage> $pages
     * @return list<TemplatePage>
     */
    private static function withoutHidden(array $pages): array
    {
        $pages = array_values(array_filter($pages, static fn (TemplatePage $page) => !$page->isHiddenByTemplate()));
        $taken = [];
        foreach (self::bySite($pages) as $siteId => $ofSite) {
            $taken[$siteId] = self::taken($siteId, array_map(static fn (TemplatePage $page) => $page->uri, $ofSite));
        }

        return array_values(array_filter($pages, static fn (TemplatePage $page) => !isset($taken[$page->siteId][$page->uri])));
    }

    /**
     * @param list<TemplatePage> $pages
     * @return array<int,non-empty-list<TemplatePage>> By site ID
     */
    private static function bySite(array $pages): array
    {
        $bySite = [];
        foreach ($pages as $page) {
            $bySite[$page->siteId][] = $page;
        }

        return $bySite;
    }

    /**
     * One view of the screen, a page of it at a time.
     *
     * @param list<int> $siteIds
     * @return list<TemplatePage>
     */
    public static function list(array $siteIds, string $state, int $offset, int $limit): array
    {
        return self::pages(self::query()->whereIntegerInRaw('siteId', $siteIds)->where('state', $state)
            ->orderBy('uri')->orderBy('siteId')->offset($offset)->limit($limit));
    }

    /**
     * How many pages there are in each view.
     *
     * @param list<int> $siteIds
     * @return array{found: int, listed: int, ignored: int}
     */
    public static function counts(array $siteIds): array
    {
        $counts = self::query()->whereIntegerInRaw('siteId', $siteIds)->groupBy('state')
            ->selectRaw('count(*) as pages')->addSelect('state')->pluck('pages', 'state');

        return [
            'found' => (int)$counts->get(TemplatePage::FOUND),
            'listed' => (int)$counts->get(TemplatePage::LISTED),
            'ignored' => (int)$counts->get(TemplatePage::IGNORED),
        ];
    }

    /**
     * How many new pages wait for somebody to say whether they belong in search.
     *
     * @param list<int> $siteIds
     * @return array<int,int> By site ID, only for sites which have some
     */
    public static function newBySite(array $siteIds): array
    {
        return self::query()->whereIntegerInRaw('siteId', $siteIds)->where('state', TemplatePage::FOUND)->groupBy('siteId')
            ->selectRaw('count(*) as pages')->addSelect('siteId')->pluck('pages', 'siteId')
            ->map(static fn (mixed $count): int => (int)$count)->all();
    }

    public static function get(int $id): ?TemplatePage
    {
        return self::pages(self::query()->where('id', $id))[0] ?? null;
    }

    public static function at(int $siteId, string $uri): ?TemplatePage
    {
        return self::pages(self::query()->where(['siteId' => $siteId, 'uriHash' => sha1($uri)]))[0] ?? null;
    }

    /** Null if its site has no address */
    public static function url(TemplatePage $page): ?string
    {
        $site = app(Sites::class)->getSiteById($page->siteId, true);

        return $site?->getBaseUrl() === null ? null : TemplatePages::url($site, $page->uri);
    }

    /** Where its values are entered, for who may (Plugin::PERMISSION_PAGES). */
    public static function editUrl(TemplatePage $page): string
    {
        return Url::cpUrl("livehand/seo/pages/$page->id");
    }

    /**
     * Which of these addresses belong to an entry, or something else with a page of its
     * own, that visitors can open: Craft shows that and not the template.
     *
     * @param list<string> $uris
     * @return array<array-key,int> Element IDs by address
     */
    public static function taken(int $siteId, array $uris): array
    {
        $found = [];
        foreach (array_chunk($uris, 500) as $chunk) {
            foreach (Pages::at($chunk)->where('s.siteId', $siteId)->get(['s.uri', 's.elementId']) as $row) {
                $found[mb_strtolower($row->uri)] = (int)$row->elementId;
            }
        }
        $taken = [];
        foreach ($found ? $uris : [] as $uri) {
            $id = $found[$uri === '' ? Element::HOMEPAGE_URI : mb_strtolower($uri)] ?? null;
            if ($id) {
                $taken[$uri] = $id;
            }
        }

        return $taken;
    }

    /** @return list<SitemapRow> The sitemap's rows for a site's listed pages */
    public static function sitemapRows(Site $site): array
    {
        $documents = new Documents();

        return self::rowsOf($site, self::withoutHidden($documents->lookups->sitePages((int)$site->id)->allListed()), $documents);
    }

    /**
     * @param list<TemplatePage> $pages Findable ones of this site
     * @return list<SitemapRow> Without the pages which don't belong in the sitemap
     */
    private static function rowsOf(Site $site, array $pages, Documents $documents): array
    {
        $isLeftOut = $documents->defaults->siteExcludesFromSitemap($site);

        return array_values(array_filter(array_map(static fn (TemplatePage $page) => SitemapPolicy::rowFor(
            $documents->resolvePage($site, $page)->document, TemplatePages::url($site, $page->uri),
            $page->overrides->excludeFromSitemap ?? $isLeftOut), $pages)));
    }

    /** Whether a check says something about this page: not about what its template sets itself. */
    public static function isWorthChecking(TemplatePage $page, string $checkId): bool
    {
        return !$page->isHiddenByTemplate() && !array_any(self::CHECKS_OF_OWN,
            static fn (string $checks, string $own) => str_starts_with($checkId, $checks) && in_array($own, $page->own, true));
    }

    /**
     * Which pages of one site don't seem to exist: their template is gone, or the last visitor
     * to see one got "Page not found".
     *
     * @param list<TemplatePage> $pages
     * @return array<array-key,true> By address
     */
    public static function gone(array $pages): array
    {
        $site = $pages ? app(Sites::class)->getSiteById($pages[0]->siteId, true) : null;

        // A site can have templates of its own, in a folder with its handle.
        return !$site ? [] : OnSite::run($site, static function () use ($pages): array {
            $templates = app(TemplateResolver::class);
            $gone = [];
            foreach ($pages as $page) {
                if ($page->isMissing || $page->template !== null && !$templates->exists($page->template, TemplateMode::Site)) {
                    $gone[$page->uri] = true;
                }
            }

            return $gone;
        });
    }

    // Changing them ----------------------------------------------------------

    /**
     * Notes what a visit has shown: a page we don't know, or what its template says now.
     *
     * @param list<string> $own
     */
    public static function note(int $siteId, string $uri, string $template, ?string $heading, array $own): void
    {
        $now = now()->utc();
        $seen = ['template' => $template, 'heading' => $heading, 'own' => $own ? implode(',', $own) : null, 'missing' => false, 'dateUpdated' => $now];
        $before = self::at($siteId, $uri);
        if ($before) {
            DB::table(self::TABLE)->where('id', $before->id)->update($seen);
        } else {
            // Somebody else's first visit may have noted it by now.
            DB::table(self::TABLE)->insertOrIgnore($seen + ['siteId' => $siteId, 'uri' => $uri, 'uriHash' => sha1($uri),
                'state' => TemplatePage::FOUND, 'dateCreated' => $now, 'uid' => (string)Str::uuid()]);
        }
        if (!$before || $before->isMissing) {
            // Whoever got "Page not found" there before wouldn't now.
            app(NotFoundLog::class)->forget([$uri], $siteId);
        }
        self::forget();
        if ($before?->state === TemplatePage::LISTED && $before->label() !== self::at($siteId, $uri)?->label()) {
            self::refreshBelow([$before]);
        }
    }

    /** Notes that a visitor got "Page not found" at the address of a known page. The next one who finds it there counts. */
    public static function miss(int $siteId, string $uri): void
    {
        self::query()->where(['siteId' => $siteId, 'uriHash' => sha1($uri)])->update(['missing' => true]);
        Visits::forget([new TemplatePage(null, $siteId, $uri)]);
        self::forget();
    }

    /** Lists a page, with what somebody entered for it. */
    public static function save(int $siteId, string $uri, ?string $name, Overrides $overrides): TemplatePage
    {
        $name = mb_substr(trim((string)$name), 0, 255);
        $name = $name === '' ? null : $name;
        $before = self::at($siteId, $uri);
        if ($before?->state === TemplatePage::LISTED && $before->name === $name && $before->overrides->toArray() === $overrides->toArray()) {
            return $before;
        }
        $values = array_filter($overrides->toArray(), static fn (mixed $value) => $value !== null);
        $row = [
            'state' => TemplatePage::LISTED,
            'name' => $name,
            'seo' => $values ? json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
        ];

        return DB::transaction(static function () use ($siteId, $uri, $row, $before) {
            $now = now()->utc();
            // Its date says when the page was last seen, which this doesn't change (see SitePages::isFromToday()).
            DB::table(self::TABLE)->upsert($row + ['siteId' => $siteId, 'uri' => $uri, 'uriHash' => sha1($uri),
                'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => (string)Str::uuid()], ['siteId', 'uriHash'], array_keys($row));
            $page = self::at($siteId, $uri) ?? new TemplatePage(null, $siteId, $uri, TemplatePage::LISTED);
            self::changed($before ? [$before] : [], [$page]);

            return $page;
        });
    }

    /**
     * Lists pages, takes them off the list, or stops asking about them. What somebody
     * entered is kept, and used again if they're listed again.
     *
     * @param list<TemplatePage> $pages
     */
    public static function setState(array $pages, string $state): void
    {
        self::write($pages, $state);
    }

    /**
     * Removes pages with everything entered for them. They're noted again if somebody
     * visits them.
     *
     * @param list<TemplatePage> $pages
     */
    public static function delete(array $pages): void
    {
        self::write($pages, null);
        Visits::forget($pages);
    }

    /**
     * @param list<TemplatePage> $pages
     * @param ?string $state Null removes them
     */
    private static function write(array $pages, ?string $state): void
    {
        $idsOf = static fn (array $pages): array => array_map(static fn (TemplatePage $page) => (int)$page->id, $pages);
        DB::transaction(static function () use ($pages, $state, $idsOf) {
            foreach (array_chunk($idsOf($pages), 1000) as $ids) {
                $query = DB::table(self::TABLE)->whereIntegerInRaw('id', $ids);
                $state === null ? $query->delete() : $query->update(['state' => $state]);
            }
            // Nothing shows a page which isn't listed.
            $isListed = $state === TemplatePage::LISTED;
            $before = array_values(array_filter($pages, static fn (TemplatePage $page) => ($page->state === TemplatePage::LISTED) !== $isListed));
            self::changed($before, $isListed ? self::pages(self::query()->whereIntegerInRaw('id', $idsOf($before))) : []);
        });
    }

    /** With Craft's garbage collection */
    public function handle(): void
    {
        FailSafe::run(self::prune(...));
    }

    /**
     * Forgets new pages which are no longer there, or whose address an entry has now, so
     * that others have room.
     */
    public static function prune(): int
    {
        $ids = [];
        foreach (self::bySite(self::pages(self::query()->where('state', TemplatePage::FOUND))) as $siteId => $pages) {
            $over = self::taken($siteId, array_map(static fn (TemplatePage $page) => $page->uri, $pages)) + self::gone($pages);
            foreach ($pages as $page) {
                if (isset($over[$page->uri])) {
                    $ids[] = (int)$page->id;
                }
            }
        }
        if (!$ids) {
            return 0;
        }
        $removed = 0;
        foreach (array_chunk($ids, 1000) as $chunk) {
            // Somebody may have added one in the meantime.
            $removed += DB::table(self::TABLE)->whereIntegerInRaw('id', $chunk)->where('state', TemplatePage::FOUND)->delete();
        }
        self::forget();

        return $removed;
    }

    /**
     * What shows these pages: their own tags, the breadcrumbs of the pages below them, and
     * whoever keeps copies. The sitemap and the checks are read from the table.
     *
     * @param list<TemplatePage> $before As they were, if they were known
     * @param list<TemplatePage> $after As they are now, if they're listed
     */
    private static function changed(array $before, array $after): void
    {
        self::forget();
        $pages = array_values(array_column([...$before, ...$after], null, 'id'));
        if (!$pages) {
            return;
        }
        // Whatever happens to this process, it's told (see Purges).
        Purges::add([0 => [0]]);
        self::refreshBelow($pages);
        self::tellSearchEngines($before, $after);
        $urls = array_values(array_filter(array_map(self::url(...), $pages), is_string(...)));
        $siteIds = array_keys(self::bySite($pages));
        DB::afterCommit(static function () use ($siteIds, $urls) {
            FailSafe::run(static fn () => event(new PagesChangedEvent([], $siteIds, $urls)));
            Later::run('livehand-seo:purges', static fn () => Purges::send([0]));
        });
    }

    /**
     * Search engines hear about the pages which came into the sitemap, changed in it or left
     * it (see IndexNow), as they do about entries.
     *
     * @param list<TemplatePage> $before
     * @param list<TemplatePage> $after
     */
    private static function tellSearchEngines(array $before, array $after): void
    {
        $indexNow = app(IndexNow::class);
        if (!$indexNow->isActive()) {
            return;
        }
        foreach (self::sitemapUrls($after) + self::sitemapUrls($before) as [$siteId, $url]) {
            $indexNow->urlChanged($siteId, $url);
        }
    }

    /**
     * @param list<TemplatePage> $pages
     * @return array<string,array{int, string}> The site ID and URL of those in the sitemap
     */
    private static function sitemapUrls(array $pages): array
    {
        $listed = array_values(array_filter($pages, static fn (TemplatePage $page) => $page->state === TemplatePage::LISTED));
        $urls = [];
        foreach (self::bySite(self::withoutHidden($listed)) as $siteId => $ofSite) {
            $site = app(Sites::class)->getSiteById($siteId, true);
            foreach ($site?->getBaseUrl() === null ? [] : self::rowsOf($site, $ofSite, new Documents()) as $row) {
                $urls["$siteId:$row->loc"] = [$siteId, $row->loc];
            }
        }

        return $urls;
    }

    /**
     * Entries have the pages above them in their breadcrumbs.
     *
     * @param list<TemplatePage> $pages
     */
    private static function refreshBelow(array $pages): void
    {
        $ids = [];
        foreach (array_chunk($pages, 500) as $chunk) {
            $ids += DB::table('livehandseo_dependencies')
                ->whereIn('dependency', array_map(static fn (TemplatePage $page) => Page::uriKey($page->siteId, $page->uri), $chunk))
                ->distinct()->pluck('elementId', 'elementId')->all();
        }
        if ($ids) {
            Changes::pages(array_map(intval(...), array_values($ids)));
            DB::afterCommit(static fn () => FailSafe::run(PublishChanges::enqueue(...)));
        }
    }

    /** What visits know about these pages is read again. */
    private static function forget(): void
    {
        DB::afterCommit(static fn () => FailSafe::run(static fn () => TagDependency::invalidate([SitePages::CACHE_TAG])));
    }

    // Rows -------------------------------------------------------------------

    private static function query(): Builder
    {
        return DB::table(self::TABLE);
    }

    /** @return list<TemplatePage> */
    private static function pages(Builder $query): array
    {
        return $query->get(TemplatePage::COLUMNS)->map(static fn (object $row) => TemplatePage::of((array)$row))->values()->all();
    }
}
