<?php

namespace livehand\seo\services;

use Craft;
use craft\base\Element;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\web\Request;
use craft\web\View;
use DateTimeImmutable;
use livehand\seo\db\Table;
use livehand\seo\engine\Doctor\HeadTags;
use livehand\seo\engine\Document\MainHeading;
use livehand\seo\engine\Document\Robots;
use livehand\seo\engine\Document\TemplateTags;
use livehand\seo\engine\Site\PagePath;
use livehand\seo\engine\Sitemap\SitemapPolicy;
use livehand\seo\engine\Sitemap\SitemapRow;
use livehand\seo\engine\Subject\Overrides;
use livehand\seo\Feature;
use livehand\seo\helpers\Inserts;
use livehand\seo\helpers\Later;
use livehand\seo\helpers\LivePages;
use livehand\seo\helpers\Sites;
use livehand\seo\helpers\StaticCaches;
use livehand\seo\Plugin;
use livehand\seo\subjects\SitePages;
use livehand\seo\subjects\TemplatePage;
use Throwable;
use yii\base\Component;
use yii\caching\TagDependency;

/**
 * Pages without an entry: templates that answer at an address of their own,
 * such as the list of a blog's articles.
 *
 * Which of them belong in search, only people know: a cart and a thank-you
 * page are templates too. So the plugin notes the ones somebody visits, and
 * people list those that do. A listed page is in the sitemap, in the checks
 * and in the breadcrumbs of the pages below it, and can have the values
 * that an entry has in its SEO field.
 *
 * What the page's template says itself (seo.set(), a <title> of its own)
 * stays on the page. The screen shows which values those are.
 *
 * Page views pay nothing for it. What they need to know is cached with the
 * rest of what these pages share (see Documents::cachedPageRules()), a page
 * is looked at once a day, and noted once the response is sent.
 */
class TemplatePages extends Component
{
    public const PAGE_SIZE = 50;

    /** New and ignored pages of one template. An address can have something variable in it: a calendar has a page for every month. */
    public const MAX_PER_TEMPLATE = 10;

    /** New pages of one site. */
    public const MAX_NEW = 200;

    /** Whose visit it is (see visitor()). */
    public const ANYONE = 'anyone';
    public const SIGNED_IN = 'signed-in';
    public const ADMIN = 'admin';

    /** Dropped when a page is noted, listed or changed. The tags of all other pages stay. */
    public const CACHE_TAG = 'livehand-seo:template-pages';

    /** What a value that the template sets itself makes pointless to check. */
    private const CHECKS_OF_OWN = [
        'title' => 'title.',
        'description' => 'description.',
        'canonical' => 'canonical.',
        'noindex' => 'robots.noindex',
        'ogImageRef' => 'social-image.',
    ];

    public function isAvailable(): bool
    {
        return Plugin::getInstance()->hasFeature(Feature::TemplatePages);
    }

    // Reading ----------------------------------------------------------------

    /** What page views need to know about a site's pages (see PageRules). */
    public function ofSite(int $siteId): SitePages
    {
        if (!$this->isAvailable()) {
            return new SitePages();
        }
        $listed = $known = $perTemplate = [];
        $new = 0;
        foreach (self::query()->where(['siteId' => $siteId])->all() as $row) {
            $page = self::page($row);
            $known[$page->uri] = $page->seen();
            if ($page->state === TemplatePage::LISTED) {
                $listed[$page->uri] = $page;
                continue;
            }
            $perTemplate[(string)$page->template] = ($perTemplate[(string)$page->template] ?? 0) + 1;
            $new += (int)($page->state === TemplatePage::FOUND);
        }
        $full = array_keys(array_filter($perTemplate, static fn(int $count): bool => $count >= self::MAX_PER_TEMPLATE));

        return new SitePages($listed, $known, array_map('strval', $full), $new >= self::MAX_NEW);
    }

    /**
     * The listed pages, of one site or of all.
     *
     * @return list<TemplatePage>
     */
    public function listed(?int $siteId = null): array
    {
        if (!$this->isAvailable()) {
            return [];
        }

        return array_map(self::page(...), self::query()
            ->where(['state' => TemplatePage::LISTED])
            ->andFilterWhere(['siteId' => $siteId])
            ->orderBy(['siteId' => SORT_ASC, 'uri' => SORT_ASC])
            ->all());
    }

    /**
     * The listed pages people can find: not hidden by their template, and
     * without an entry that has their address by now.
     *
     * @return list<TemplatePage>
     */
    public function findable(?int $siteId = null): array
    {
        return $this->withoutHidden($this->listed($siteId));
    }

    /**
     * @param list<TemplatePage> $pages
     * @return list<TemplatePage>
     */
    private function withoutHidden(array $pages): array
    {
        $pages = array_values(array_filter($pages, static fn(TemplatePage $page): bool => !$page->isHiddenByTemplate()));
        $taken = [];
        foreach (self::bySite($pages) as $siteId => $ofSite) {
            $taken[$siteId] = $this->taken($siteId, array_map(static fn(TemplatePage $page): string => $page->uri, $ofSite));
        }

        return array_values(array_filter($pages, static fn(TemplatePage $page): bool => !isset($taken[$page->siteId][$page->uri])));
    }

    /**
     * @param list<TemplatePage> $pages
     * @return array<int, non-empty-list<TemplatePage>> by site ID
     */
    public static function bySite(array $pages): array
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
    public function list(array $siteIds, string $state, int $offset, int $limit): array
    {
        return array_map(self::page(...), self::query()
            ->where(['siteId' => $siteIds, 'state' => $state])
            ->orderBy(['uri' => SORT_ASC, 'siteId' => SORT_ASC])
            ->offset($offset)
            ->limit($limit)
            ->all());
    }

    /**
     * How many pages there are in each view.
     *
     * @param list<int> $siteIds
     * @return array{found: int, listed: int, ignored: int}
     */
    public function counts(array $siteIds): array
    {
        $counts = (new Query())
            ->select(['state', 'count' => 'COUNT(*)'])
            ->from(Table::TEMPLATE_PAGES)
            ->where(['siteId' => $siteIds])
            ->groupBy(['state'])
            ->pairs();

        return [
            'found' => (int)($counts[TemplatePage::FOUND] ?? 0),
            'listed' => (int)($counts[TemplatePage::LISTED] ?? 0),
            'ignored' => (int)($counts[TemplatePage::IGNORED] ?? 0),
        ];
    }

    /**
     * How many new pages wait for somebody to say whether they belong in
     * search.
     *
     * @param list<int> $siteIds
     * @return array<int, int> by site ID, only for sites with some
     */
    public function newBySite(array $siteIds): array
    {
        return array_map('intval', (new Query())
            ->select(['siteId', 'count' => 'COUNT(*)'])
            ->from(Table::TEMPLATE_PAGES)
            ->where(['siteId' => $siteIds, 'state' => TemplatePage::FOUND])
            ->groupBy(['siteId'])
            ->pairs());
    }

    public function get(int $id): ?TemplatePage
    {
        $row = self::query()->where(['id' => $id])->one();

        return is_array($row) ? self::page($row) : null;
    }

    public function at(int $siteId, string $uri): ?TemplatePage
    {
        $row = self::query()->where(['siteId' => $siteId, 'uriHash' => sha1($uri)])->one();

        return is_array($row) ? self::page($row) : null;
    }

    public static function url(TemplatePage $page): string
    {
        return UrlHelper::siteUrl($page->uri, null, null, $page->siteId);
    }

    /** Where its values are entered, for who may (Plugin::PERMISSION_PAGES). */
    public static function editUrl(TemplatePage $page): string
    {
        return UrlHelper::cpUrl('livehand/seo/pages/' . $page->id);
    }

    /**
     * Which of these addresses belong to an entry, or something else with a
     * page of its own, that visitors can open: Craft shows that and not the
     * template.
     *
     * @param list<string> $uris
     * @return array<array-key, int> element ID by address
     */
    public function taken(int $siteId, array $uris): array
    {
        if ($uris === []) {
            return [];
        }
        // Craft ignores capitals in an address, but only MySQL and MariaDB do so without being asked to.
        $column = Craft::$app->getDb()->getIsMysql() ? 'es.uri' : 'lower([[es.uri]])';
        $stored = static fn(string $uri): string => $uri === '' ? Element::HOMEPAGE_URI : mb_strtolower($uri);
        $rows = (new Query())
            ->select(['es.elementId', 'es.siteId', 'es.uri', 'e.type'])
            ->from(['es' => CraftTable::ELEMENTS_SITES])
            ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[es.elementId]]')
            ->where([
                'es.siteId' => $siteId,
                $column => array_map($stored, $uris),
                'e.draftId' => null,
                'e.revisionId' => null,
                'e.dateDeleted' => null,
            ])
            ->all();
        $elementIds = [];
        foreach (LivePages::filter($rows) as $row) {
            $elementIds[mb_strtolower((string)$row['uri'])] = (int)$row['elementId'];
        }
        $taken = [];
        foreach ($uris as $uri) {
            if (isset($elementIds[$stored($uri)])) {
                $taken[$uri] = $elementIds[$stored($uri)];
            }
        }

        return $taken;
    }

    /**
     * The sitemap's rows for a site's listed pages.
     *
     * @return list<SitemapRow>
     */
    public function sitemapRows(Site $site): array
    {
        return $this->rowsOf($site, $this->findable((int)$site->id));
    }

    /**
     * @param list<TemplatePage> $pages findable ones of this site
     * @return list<SitemapRow> without the pages that don't belong in the sitemap
     */
    private function rowsOf(Site $site, array $pages): array
    {
        $documents = Plugin::getInstance()->getDocuments();
        $isLeftOut = Plugin::getInstance()->getDefaults()->siteExcludesFromSitemap($site);

        return array_values(array_filter(array_map(static fn(TemplatePage $page): ?SitemapRow => SitemapPolicy::rowFor(
            $documents->resolvePage($site, $page)->document,
            self::url($page),
            $page->overrides->excludeFromSitemap ?? $isLeftOut,
        ), $pages)));
    }

    /** Whether a check says something about this page: not about what its template sets itself. */
    public static function isWorthChecking(TemplatePage $page, string $checkId): bool
    {
        foreach (self::CHECKS_OF_OWN as $own => $checks) {
            if (str_starts_with($checkId, $checks) && in_array($own, $page->own, true)) {
                return false;
            }
        }

        return !$page->isHiddenByTemplate();
    }

    // Finding pages ----------------------------------------------------------

    /**
     * Called on a page's first visit each day, and on every one by an admin
     * or if its template sets tags itself (see Documents::newPage()). Notes
     * the page if it's unknown, and what its template says itself if that
     * has changed.
     *
     * @param string $template the template it was made with
     * @param string $html the finished page, as it left the template
     */
    public function visited(string $template, string $html): void
    {
        $documents = Plugin::getInstance()->getDocuments();
        $new = $documents->newPage();
        $end = stripos($html, '</head>');
        if ($new === null || $end === false || !$this->isAvailable() || self::isMember()) {
            return;
        }
        ['path' => $path, 'siteName' => $siteName, 'pages' => $pages] = $new;
        $known = $pages->known[$path] ?? null;
        if ($known === null && (!$pages->hasRoomFor($template) || !PagePath::isPlain($path) || PagePath::isPersonal($path))) {
            return;
        }

        $site = Craft::$app->getSites()->getCurrentSite();
        $url = UrlHelper::siteUrl($path, null, null, $site->id);
        $head = substr($html, 0, $end);
        $ours = $documents->isHeadRendered() ? $new['tags'] : '';
        $isHidden = TemplateTags::hides($head, $ours) || $documents->overrides()->hides($url) || self::isHiddenByHeader();
        if ($known === null && ($isHidden || self::isHiddenByRule($url))) {
            return;
        }
        $own = array_values(array_unique([
            ...$documents->overrides()->names(),
            ...TemplateTags::in($head, $ours),
            ...($isHidden ? [TemplatePage::HIDDEN] : []),
        ]));
        $heading = $path !== '' ? MainHeading::in($html, $siteName) : null;
        $template = mb_substr($template, 0, 255);
        $siteId = (int)$site->id;
        // Many can visit a new page at once, and a heading can be another one
        // on every view ("Good morning"): once a minute, or once a day.
        if ($known !== TemplatePage::fingerprint($template, $heading, $own)
            && self::isFirst('noted', $siteId, $path, $known === null ? 60 : 86400)) {
            Later::run('noting a page without an entry', fn() => $this->note($siteId, $path, $template, $heading, $own));
        }
    }

    /** Whether the template sends a header that keeps the page out of search. Those of the site's own rules are added later. */
    private static function isHiddenByHeader(): bool
    {
        // Craft sends one with every page of a site that turns crawlers away: that says nothing about this page.
        if (Craft::$app->getConfig()->getGeneral()->disallowRobots) {
            return false;
        }
        $values = Craft::$app->getResponse()->getHeaders()->get('X-Robots-Tag', [], false);

        return HeadTags::blocksIndexing(HeadTags::headerRobotsRules(array_values(array_map('strval', (array)$values))));
    }

    /** Whether one of the site's robots header rules keeps it out. */
    private static function isHiddenByRule(string $url): bool
    {
        $path = (string)(parse_url($url, PHP_URL_PATH) ?: '/');
        $robots = Plugin::getInstance()->getCrawl()->robotsHeaderRules()->robotsFor($path, new Robots());

        return $robots !== null && !$robots[0]->index;
    }

    /**
     * Called as Craft starts handling an exception. If a visitor gets "Page
     * not found" at the address of a known page, that's noted, until
     * somebody finds the page there again.
     */
    public function watch(Throwable $exception): void
    {
        if (NotFoundLog::isPageNotFound($exception) && $this->isAvailable()) {
            Later::run('noting that a page without an entry is gone', $this->notFound(...));
        }
    }

    /**
     * Only for the address itself: "/Blog", "/blog/p99" and "/blog?tag=x" can
     * be missing while "/blog" is there.
     */
    private function notFound(): void
    {
        $request = Craft::$app->getRequest();
        if (Craft::$app->getResponse()->getStatusCode() !== 404 || self::visitor() === null || self::isMember() || $request->getPageNum() !== 1) {
            return;
        }
        $path = trim($request->getPathInfo(), '/');
        $siteId = (int)Craft::$app->getSites()->getCurrentSite()->id;
        // A page can be there on one visit and not on the next: once an hour.
        if (!isset(self::present($siteId)[$path]) || !self::isFirst('missing', $siteId, $path, 3600)) {
            return;
        }
        Db::update(Table::TEMPLATE_PAGES, ['missing' => true], ['siteId' => $siteId, 'uriHash' => sha1($path)]);
        $cache = Craft::$app->getCache();
        TagDependency::invalidate($cache, self::CACHE_TAG);
        // The next visitor who finds it counts, also if it's not the first one today.
        $cache->delete(self::markKey('noted', $siteId, $path));
        Plugin::getInstance()->getDocuments()->forgetVisits($path);
    }

    /**
     * The known pages of a site that visitors got the last time, by address.
     * Kept apart from what a page view needs: most "Page not found" are at
     * addresses nobody knows, and seeing that should cost next to nothing.
     * For an hour at most, in case a page is noted while this is read.
     *
     * @return array<array-key, true>
     */
    private static function present(int $siteId): array
    {
        return Craft::$app->getCache()->getOrSet(
            "livehand-seo:present-pages:{$siteId}",
            static fn(): array => array_fill_keys(self::query()->select(['uri'])->where(['siteId' => $siteId, 'missing' => false])->column(), true),
            3600,
            new TagDependency(['tags' => self::CACHE_TAG]),
        );
    }

    /**
     * Whether this is the first time in so many seconds that something is
     * done for a page. Always for an admin: someone who has just changed the
     * template expects to see that. Only for pages that are known or about
     * to be: there's no end to addresses.
     */
    private static function isFirst(string $what, int $siteId, string $uri, int $seconds): bool
    {
        return self::visitor() === self::ADMIN || Craft::$app->getCache()->add(self::markKey($what, $siteId, $uri), 1, $seconds);
    }

    private static function markKey(string $what, int $siteId, string $uri): string
    {
        return "livehand-seo:page-{$what}:{$siteId}:" . sha1($uri);
    }

    /**
     * Whose visit this is, if it shows what everyone sees at this address:
     * null for a preview, or for what somebody searched for. People who are
     * signed in count apart, as they may get a page of their own. Asked on
     * all these page views, so it only uses what Craft has looked up by then.
     */
    public static function visitor(): ?string
    {
        $request = Craft::$app->getRequest();
        if (!$request instanceof Request || $request->getMethod() !== 'GET' || $request->getIsPreview()
            || $request->getToken() !== null || $request->getQueryStringWithoutPath() !== '') {
            return null;
        }
        $user = Craft::$app->getUser();

        return match (true) {
            $user->getIsGuest() => self::ANYONE,
            $user->getIsAdmin() => self::ADMIN,
            default => self::SIGNED_IN,
        };
    }

    /** Whether it's a member's own page, which can have their name in its heading. */
    private static function isMember(): bool
    {
        $user = Craft::$app->getUser();

        return !$user->getIsGuest() && !$user->checkPermission('accessCp');
    }

    /** @param list<string> $own */
    private function note(int $siteId, string $uri, string $template, ?string $heading, array $own): void
    {
        $seen = ['template' => $template, 'heading' => $heading, 'own' => $own !== [] ? implode(',', $own) : null, 'missing' => false];
        $before = $this->at($siteId, $uri);
        if ($before === null) {
            // Somebody else's first visit may have noted it by now.
            Inserts::addMany(
                Table::TEMPLATE_PAGES,
                ['siteId', 'uri', 'uriHash', 'state', ...array_keys($seen)],
                [[$siteId, $uri, sha1($uri), TemplatePage::FOUND, ...array_values($seen)]],
                ignoreDuplicates: true,
            );
        } else {
            Db::update(Table::TEMPLATE_PAGES, $seen, ['id' => $before->id]);
        }
        if ($before === null || $before->isMissing) {
            // Whoever got "Page not found" there before wouldn't now.
            Plugin::getInstance()->getNotFoundLog()->forget([$uri], $siteId);
        }
        TagDependency::invalidate(Craft::$app->getCache(), self::CACHE_TAG);
        if ($before?->state !== TemplatePage::LISTED) {
            return;
        }
        // Whether it's in the sitemap, and what's worth checking.
        self::refreshLists([$before]);
        if ($this->at($siteId, $uri)?->label() !== $before->label()) {
            TagDependency::invalidate(Craft::$app->getCache(), Documents::PAGE_HEAD_TAG);
            self::refreshBelow([$before]);
            // The request is over: nothing else sends these on.
            Plugin::getInstance()->getDependencies()->flush();
        }
    }

    // Changing them ----------------------------------------------------------

    /** Lists a page, with what somebody entered for it. */
    public function save(int $siteId, string $uri, ?string $name, Overrides $overrides): TemplatePage
    {
        $name = mb_substr(trim((string)$name), 0, 255);
        $name = $name !== '' ? $name : null;
        $before = $this->at($siteId, $uri);
        if ($before?->state === TemplatePage::LISTED && $before->name === $name && $before->overrides->toArray() === $overrides->toArray()) {
            return $before;
        }
        $values = array_filter($overrides->toArray(), static fn(mixed $value): bool => $value !== null);
        $row = [
            'state' => TemplatePage::LISTED,
            'name' => $name,
            'seo' => $values !== [] ? Json::encode($values) : null,
        ];
        Db::upsert(Table::TEMPLATE_PAGES, ['siteId' => $siteId, 'uriHash' => sha1($uri), 'uri' => $uri] + $row, $row);
        $page = $this->at($siteId, $uri) ?? new TemplatePage(null, $siteId, $uri, TemplatePage::LISTED);
        $this->changed($before !== null ? [$before] : [], [$page]);

        return $page;
    }

    /**
     * Lists pages, takes them off the list, or stops asking about them. What
     * somebody entered is kept, and used again if they're listed again.
     *
     * @param list<TemplatePage> $pages
     */
    public function setState(array $pages, string $state): void
    {
        $this->write($pages, $state);
    }

    /**
     * Removes pages with everything entered for them. They're noted again
     * if somebody visits them.
     *
     * @param list<TemplatePage> $pages
     */
    public function delete(array $pages): void
    {
        $this->write($pages, null);
        // The next visit counts, also if it isn't the first one today.
        TagDependency::invalidate(Craft::$app->getCache(), Documents::PAGE_HEAD_TAG);
        foreach ($pages as $page) {
            Craft::$app->getCache()->delete(self::markKey('noted', $page->siteId, $page->uri));
        }
    }

    /**
     * @param list<TemplatePage> $pages
     * @param string|null $state null removes them
     */
    private function write(array $pages, ?string $state): void
    {
        $where = ['id' => array_map(static fn(TemplatePage $page): ?int => $page->id, $pages)];
        $state !== null
            ? Db::update(Table::TEMPLATE_PAGES, ['state' => $state], $where)
            : Db::delete(Table::TEMPLATE_PAGES, $where);
        TagDependency::invalidate(Craft::$app->getCache(), self::CACHE_TAG);
        // Nothing shows a page that isn't listed.
        $isListed = $state === TemplatePage::LISTED;
        $before = array_values(array_filter($pages, static fn(TemplatePage $page): bool => ($page->state === TemplatePage::LISTED) !== $isListed));
        if ($before !== []) {
            $where = ['id' => array_map(static fn(TemplatePage $page): ?int => $page->id, $before)];
            $this->changed($before, $isListed ? array_map(self::page(...), self::query()->where($where)->all()) : []);
        }
    }

    /**
     * Forgets new pages that are no longer there, or whose address an entry
     * has now, so that others have room. Runs with Craft's garbage collection.
     */
    public function prune(): int
    {
        $ids = [];
        foreach (self::bySite(array_map(self::page(...), self::query()->where(['state' => TemplatePage::FOUND])->all())) as $siteId => $pages) {
            $taken = $this->taken($siteId, array_map(static fn(TemplatePage $page): string => $page->uri, $pages));
            $gone = $this->gone($pages);
            foreach ($pages as $page) {
                if (isset($taken[$page->uri]) || isset($gone[$page->uri])) {
                    $ids[] = (int)$page->id;
                }
            }
        }
        if ($ids === []) {
            return 0;
        }
        // Somebody may have added one in the meantime.
        $removed = Db::delete(Table::TEMPLATE_PAGES, ['id' => $ids, 'state' => TemplatePage::FOUND]);
        TagDependency::invalidate(Craft::$app->getCache(), self::CACHE_TAG);

        return $removed;
    }

    /**
     * Which pages of one site don't seem to exist: their template is gone, or
     * the last visitor to see one got "Page not found".
     *
     * @param list<TemplatePage> $pages
     * @return array<array-key, true> by address
     */
    public function gone(array $pages): array
    {
        $site = $pages !== [] ? Craft::$app->getSites()->getSiteById($pages[0]->siteId) : null;
        if ($site === null) {
            return [];
        }
        // A site can have templates of its own, in a folder with its handle.
        return Sites::on($site, static function() use ($pages): array {
            $view = Craft::$app->getView();
            $gone = [];
            foreach ($pages as $page) {
                if ($page->isMissing || ($page->template !== null && !$view->doesTemplateExist($page->template, View::TEMPLATE_MODE_SITE))) {
                    $gone[$page->uri] = true;
                }
            }

            return $gone;
        });
    }

    /**
     * Refreshes what shows pages that were just listed, changed or taken off
     * the list.
     *
     * @param list<TemplatePage> $before as they were, if they were known
     * @param list<TemplatePage> $after as they are now, if they're listed
     */
    private function changed(array $before, array $after): void
    {
        TagDependency::invalidate(Craft::$app->getCache(), [self::CACHE_TAG, Documents::PAGE_HEAD_TAG]);
        Plugin::getInstance()->getDocuments()->forgetResolvers();
        $pages = array_values(array_column([...$before, ...$after], null, 'id'));
        self::refreshLists($pages);
        self::refreshBelow($pages);
        $this->tellSearchEngines($before, $after);
        StaticCaches::urlsChanged(array_map(static fn(array $ofSite): array => array_map(self::url(...), $ofSite), self::bySite($pages)));
    }

    /**
     * The sitemaps and the checks that have these pages.
     *
     * @param list<TemplatePage> $pages
     */
    private static function refreshLists(array $pages): void
    {
        foreach (array_keys(self::bySite($pages)) as $siteId) {
            Plugin::getInstance()->getSitemaps()->invalidate($siteId);
        }
        Findings::countsChanged();
    }

    /**
     * The entries below these pages, which have their names in their
     * breadcrumbs. Those of pages without an entry are kept under
     * Documents::PAGE_HEAD_TAG.
     *
     * @param list<TemplatePage> $pages
     */
    private static function refreshBelow(array $pages): void
    {
        Plugin::getInstance()->getDependencies()->queueDependents(array_map(
            static fn(TemplatePage $page): string => Dependencies::uriKey($page->siteId, $page->uri),
            $pages,
        ));
    }

    /**
     * Search engines hear about the pages that came into the sitemap, changed
     * in it or left it (see IndexNow), as they do about entries.
     *
     * @param list<TemplatePage> $before
     * @param list<TemplatePage> $after
     */
    private function tellSearchEngines(array $before, array $after): void
    {
        $indexNow = Plugin::getInstance()->getIndexNow();
        if (!$indexNow->isActive()) {
            return;
        }
        $was = $this->sitemapUrls($before);
        $is = $this->sitemapUrls($after);
        $indexNow->collecting(static function() use ($indexNow, $was, $is): void {
            foreach ($is as [$siteId, $url]) {
                $indexNow->pageChanged($siteId, $url, new DateTimeImmutable());
            }
            foreach (array_diff_key($was, $is) as [$siteId, $url]) {
                $indexNow->pageRemoved($siteId, $url);
            }
        });
    }

    /**
     * @param list<TemplatePage> $pages
     * @return array<string, array{int, string}> the site ID and URL of those in the sitemap
     */
    private function sitemapUrls(array $pages): array
    {
        $listed = array_values(array_filter($pages, static fn(TemplatePage $page): bool => $page->state === TemplatePage::LISTED));
        $urls = [];
        foreach (self::bySite($this->withoutHidden($listed)) as $siteId => $ofSite) {
            $site = Craft::$app->getSites()->getSiteById($siteId);
            foreach ($site !== null ? $this->rowsOf($site, $ofSite) : [] as $row) {
                $urls["{$siteId}:{$row->loc}"] = [$siteId, $row->loc];
            }
        }

        return $urls;
    }

    // Rows -------------------------------------------------------------------

    private static function query(): Query
    {
        return (new Query())
            ->select(['id', 'siteId', 'uri', 'state', 'template', 'heading', 'own', 'missing', 'name', 'seo'])
            ->from(Table::TEMPLATE_PAGES);
    }

    /** @param array<string, mixed> $row */
    private static function page(array $row): TemplatePage
    {
        $values = is_string($row['seo']) ? Json::decodeIfJson($row['seo']) : null;

        return new TemplatePage(
            id: (int)$row['id'],
            siteId: (int)$row['siteId'],
            uri: (string)$row['uri'],
            state: (string)$row['state'],
            template: $row['template'],
            heading: $row['heading'],
            own: (string)$row['own'] !== '' ? explode(',', (string)$row['own']) : [],
            name: $row['name'],
            overrides: Overrides::fromArray(is_array($values) ? $values : []),
            isMissing: (bool)$row['missing'],
        );
    }
}
