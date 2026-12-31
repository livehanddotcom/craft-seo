<?php

namespace livehand\seo\services;

use Craft;
use craft\base\Element;
use craft\db\Query;
use craft\elements\Category;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\models\Site;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use livehand\seo\db\Table;
use livehand\seo\helpers\ElementUrls;
use livehand\seo\helpers\Inserts;
use livehand\seo\engine\Document\SeoDocument;
use craft\events\ConfigEvent;
use livehand\seo\engine\Sitemap\CustomUrls;
use livehand\seo\engine\Sitemap\SitemapFile;
use livehand\seo\events\RegisterSitemapUrlsEvent;
use livehand\seo\Feature;
use livehand\seo\engine\Sitemap\SitemapPolicy;
use livehand\seo\engine\Sitemap\SitemapRow;
use livehand\seo\engine\Sitemap\SitemapXml;
use livehand\seo\helpers\Sites;
use livehand\seo\helpers\TagsBefore;
use livehand\seo\Plugin;
use livehand\seo\subjects\ElementSubject;
use livehand\seo\sources\PageSources;
use yii\base\Application;
use yii\base\Component;
use yii\caching\TagDependency;
use yii\queue\cli\Queue as CliQueue;

/**
 * XML sitemaps, served from rows stored by the save pipeline:
 *
 *   element saved → ResolveDocuments job → Documents::resolveAndStoreMany()
 *     → storeRow(): one row per listed page (or the row is removed)
 *   GET /sitemap.xml → indexXml(): one file per group and page
 *   GET /sitemaps/entries-blog-1.xml → fileXml()
 *
 * Rows are grouped by section (entries), category group, page source group
 * (Commerce product type, …), or element type. A row lists the page's videos (from its
 * VideoObject JSON-LD); news sections also get /sitemaps/news.xml (see
 * NewsSitemap).
 * They're stored by UID, so renaming a handle changes file names, not data.
 * Scheduled and expired entries are filtered when serving, and cached
 * output expires at the next scheduled change.
 */
class Sitemaps extends Component
{
    /**
     * Sitemap file name prefixes besides the page sources' (products-…):
     * entries-{sectionHandle}, categories-{groupHandle}, type-{refHandle}.
     */
    public const NAME_PREFIXES = 'entries|categories|type';

    /** URLs per sitemap file: well under the protocol's 50,000, so files stay small and fast. */
    public const PAGE_SIZE = 2000;

    private const CACHE_TAG = 'livehand-seo:sitemap:';

    /** @var array<int, true> sites whose cached files go at the end of the request */
    private array $staleSites = [];

    private bool $staleRegistered = false;
    private const CACHE_DURATION = 3600;

    /**
     * Custom URLs and other sitemaps, per site, in project config:
     * livehandSeo.sitemaps.{siteUid}: {urls: [{url, lastmod?}], sitemaps: [{url, lastmod?}]}
     */
    public const CUSTOM_CONFIG_KEY = 'livehandSeo.sitemaps';

    /** The custom sitemap file's name: /sitemaps/custom-1.xml. */
    public const CUSTOM_NAME = 'custom';

    /** @event RegisterSitemapUrlsEvent Add URLs to a site's custom sitemap file from code. */
    public const EVENT_REGISTER_URLS = 'registerUrls';

    /** Columns storeRow() compares; Documents loads them for many pages at once. */
    public const STORED_COLUMNS = ['elementId', 'siteId', 'groupKey', 'title', 'row', 'contentHash', 'lastModified', 'postDate', 'expiryDate'];

    /**
     * Stores, updates or removes the element's row, from the document just
     * resolved for it. lastmod moves only when the SEO output or the page's
     * own content changes, to when its content last changed.
     *
     * @param string $pageContentHash the page's own content; see Documents::resolveAndStore()
     * @param array<string, mixed>|false|null $existing the stored row (STORED_COLUMNS) if
     *     already loaded, false when there is none, null to look it up
     * @param string|null $documentHash $document->hash(), if already worked out
     * @param ElementSubject|null $subject the subject the document was resolved from, to reuse
     * @param bool $contentChanged the page's own content changed since it was last stored
     */
    public function storeRow(
        Element $element,
        SeoDocument $document,
        string $pageContentHash,
        DateTimeInterface $contentChangedAt,
        array|false|null $existing = null,
        ?string $documentHash = null,
        ?ElementSubject $subject = null,
        bool $contentChanged = false,
    ): void {
        $published = $this->isPublished($element);
        $excluded = $published && $this->isExcluded($element, $subject);
        // Finding a page's images costs queries: only for a page that's
        // listed (Documents found them already, with their dependencies).
        $images = $published && !$excluded && $subject !== null && Plugin::getInstance()->getDocuments()->isIndexable($element)
            ? $subject->contentImages()
            : [];
        $row = $published
            ? SitemapPolicy::rowFor(
                $document,
                ElementUrls::of($element),
                $excluded,
                videos: Plugin::getInstance()->hasFeature(Feature::VideoSitemap),
                images: $images,
            )
            : null;
        if ($row === null) {
            if ($existing !== false) {
                $this->deleteRow((int)$element->id, (int)$element->siteId);
            }

            return;
        }
        // Not just cached output: the page as listed, for IndexNow.
        $url = $row->loc;

        $where = ['elementId' => $element->id, 'siteId' => $element->siteId];
        $contentHash = hash('sha256', ($documentHash ?? $document->hash()) . ':' . $pageContentHash);
        $groupKey = self::groupKey($element);
        // For llms.txt's lists, which order and label pages by title.
        $title = $element->title !== null ? mb_substr((string)$element->title, 0, 255) : null;
        // Entries, Commerce and Digital Products products, Calendar events.
        $postDate = self::dateOf($element, 'postDate');
        $expiryDate = self::dateOf($element, 'expiryDate');

        $existing ??= (new Query())
            ->select(self::STORED_COLUMNS)
            ->from(Table::SITEMAP_ROWS)
            ->where($where)
            ->one();

        // A future-dated (or expired) page isn't live: search engines asked to
        // recrawl it would find nothing. Its ping is held (see Schedule) until
        // the post date, when the page's scheduled refresh lands here again.
        $now = gmdate('Y-m-d H:i:s');
        $live = self::isLive($postDate, $expiryDate, $now);
        $indexNow = Plugin::getInstance()->getIndexNow();
        $schedule = Plugin::getInstance()->getSchedule();
        if ($live && $postDate !== null && $indexNow->isCollecting()
            && $postDate >= gmdate('Y-m-d H:i:s', time() - Schedule::PING_WINDOW_SECONDS)
            && $schedule->takeHeldPing((int)$element->id, (int)$element->siteId)) {
            $indexNow->pageChanged((int)$element->siteId, $url, new DateTimeImmutable());
        }

        if ($existing
            && $existing['contentHash'] === $contentHash
            && $existing['groupKey'] === $groupKey
            && $existing['title'] === $title
            && $existing['postDate'] === $postDate
            && $existing['expiryDate'] === $expiryDate
            // What the row lists (videos, say) can change under the same
            // output hash, after a plugin update. Compared as data: the
            // database may store JSON with its keys reordered.
            && self::decodeRow($existing['row'] ?? null) == $row->toArray()
        ) {
            return;
        }

        $lastModified = $existing && $existing['contentHash'] === $contentHash
            ? $existing['lastModified']
            : Db::prepareDateForDb($contentChangedAt);

        $values = $where + [
            'groupKey' => $groupKey,
            'title' => $title,
            // lastmod lives in its own column; the row holds the rest.
            'row' => $row->toArray(),
            'lastModified' => $lastModified,
            'contentHash' => $contentHash,
            'postDate' => $postDate,
            'expiryDate' => $expiryDate,
        ];
        // Written with the batch's other rows (see Inserts).
        Inserts::upsert(Table::SITEMAP_ROWS, $values, ['elementId', 'siteId']);

        // New in the sitemap, its own content changed, or live again after
        // a new schedule: worth a recrawl. New tags alone (a defaults
        // change) aren't. Not live yet: the ping waits for its post date.
        $wasLive = $existing && self::isLive($existing['postDate'], $existing['expiryDate'], $now);
        $rescheduled = $existing && ($existing['postDate'] !== $postDate || $existing['expiryDate'] !== $expiryDate);
        if ($live && (!$existing || $contentChanged || !$wasLive)) {
            $indexNow->pageChanged((int)$element->siteId, $url, $live && $existing && !$wasLive ? new DateTimeImmutable() : $contentChangedAt);
        } elseif (!$live && $postDate !== null && $postDate > $now
            && (!$existing || $contentChanged || $rescheduled) && $indexNow->isActive()) {
            $schedule->holdPing((int)$element->id, (int)$element->siteId);
        }

        $siteId = (int)$element->siteId;
        Inserts::afterWrite("sitemaps:{$siteId}", fn() => $this->invalidate($siteId));
    }

    /** Removes the element's rows in every site. */
    public function deleteRowsOf(int $elementId): void
    {
        $this->deleteRowsOfMany([$elementId]);
    }

    /**
     * Removes these elements' rows in every site: a few queries for the
     * lot, and each site's cached files dropped once, at the end of the
     * request.
     *
     * @param list<int> $elementIds
     */
    public function deleteRowsOfMany(array $elementIds): void
    {
        if ($elementIds === []) {
            return;
        }
        $where = ['elementId' => $elementIds];
        $siteIds = (new Query())
            ->select(['siteId'])
            ->distinct()
            ->from(Table::SITEMAP_ROWS)
            ->where($where)
            ->column();
        if ($siteIds === []) {
            return;
        }
        $listed = $this->listedUrls($where);
        Db::delete(Table::SITEMAP_ROWS, $where);
        foreach ($siteIds as $siteId) {
            $this->invalidateLater((int)$siteId);
        }
        foreach ($listed as [$siteId, $url]) {
            Plugin::getInstance()->getIndexNow()->pageRemoved($siteId, $url, deleted: true);
        }
        // Cancelled before they went live: nothing to announce any more.
        Plugin::getInstance()->getSchedule()->dropPings($elementIds);
    }

    /** Removes a page's row in one site. */
    public function deleteRow(int $elementId, int $siteId): void
    {
        $where = ['elementId' => $elementId, 'siteId' => $siteId];
        $listed = $this->listedUrls($where);
        $deleted = Db::delete(Table::SITEMAP_ROWS, $where);
        if ($deleted > 0) {
            $this->invalidate($siteId);
            foreach ($listed as [$listedSiteId, $url]) {
                Plugin::getInstance()->getIndexNow()->pageRemoved($listedSiteId, $url);
            }
            Plugin::getInstance()->getSchedule()->dropPings([$elementId], $siteId);
        }
    }

    /**
     * The URLs rows list, before they're removed, for telling search
     * engines they're gone. Not those of pages whose post date is still to
     * come: nobody has been told about them, and nobody should be.
     *
     * @param array<string, mixed> $where
     * @return list<array{int, string}> site ID and URL
     */
    private function listedUrls(array $where): array
    {
        if (!Plugin::getInstance()->getIndexNow()->isActive()) {
            return [];
        }
        $listed = [];
        foreach ((new Query())->select(['siteId', 'row'])->from(Table::SITEMAP_ROWS)->where($where)
            ->andWhere(['or', ['postDate' => null], ['<=', 'postDate', gmdate('Y-m-d H:i:s')]])->all() as $stored) {
            $row = is_string($stored['row']) ? Json::decodeIfJson($stored['row']) : $stored['row'];
            if (is_array($row) && is_string($row['loc'] ?? null)) {
                $listed[] = [(int)$stored['siteId'], $row['loc']];
            }
        }

        return $listed;
    }

    /**
     * The sitemap index for a site. Empty (but valid) when nothing is listed
     * yet, so search engines don't report a missing sitemap.
     */
    public function indexXml(Site $site): string
    {
        return (string)$this->cached($site, 'index', function() use ($site): string {
            $files = [];
            foreach ($this->groups($site) as $group) {
                for ($page = 1; $page <= $group['pages']; $page++) {
                    $files[] = new SitemapFile($group['urls'][$page - 1], $group['lastModified']);
                }
            }
            // The Google News sitemap, then custom URLs, then other sitemaps the site links to.
            $news = Plugin::getInstance()->getNewsSitemap()->indexFile($site);
            if ($news !== null) {
                $files[] = $news;
            }
            foreach (array_chunk($this->customRows($site), self::PAGE_SIZE) as $i => $chunk) {
                $dates = array_filter(array_map(static fn(SitemapRow $row): ?DateTimeImmutable => $row->lastModified, $chunk));
                $files[] = new SitemapFile(
                    UrlHelper::siteUrl('sitemaps/' . self::CUSTOM_NAME . '-' . ($i + 1) . '.xml', null, null, $site->id),
                    $dates !== [] ? max($dates) : null,
                );
            }
            $baseUrl = $site->getBaseUrl();
            if ($baseUrl !== null) {
                array_push($files, ...CustomUrls::sitemapFiles($this->custom($site->uid)['sitemaps'], $baseUrl));
            }

            return (new SitemapXml())->index($files);
        });
    }

    public function registerProjectConfigHandlers(): void
    {
        Craft::$app->getProjectConfig()
            ->onAdd(self::CUSTOM_CONFIG_KEY . '.{uid}', [$this, 'handleChangedCustom'])
            ->onUpdate(self::CUSTOM_CONFIG_KEY . '.{uid}', [$this, 'handleChangedCustom'])
            ->onRemove(self::CUSTOM_CONFIG_KEY . '.{uid}', [$this, 'handleChangedCustom']);
    }

    /**
     * A site's custom URLs and other sitemaps, as entered.
     *
     * @return array{urls: list<array{url: string, lastmod?: string}>, sitemaps: list<array{url: string, lastmod?: string}>}
     */
    public function custom(string $siteUid): array
    {
        $stored = Craft::$app->getProjectConfig()->get(self::CUSTOM_CONFIG_KEY . '.' . $siteUid);

        return [
            'urls' => self::entries(is_array($stored) ? ($stored['urls'] ?? []) : []),
            'sitemaps' => self::entries(is_array($stored) ? ($stored['sitemaps'] ?? []) : []),
        ];
    }

    /**
     * Saves a site's custom URLs and other sitemaps (blank rows dropped).
     * Validate first with CustomUrls::errors().
     *
     * @param array<array-key, mixed> $urls
     * @param array<array-key, mixed> $sitemaps
     */
    public function saveCustom(string $siteUid, array $urls, array $sitemaps): void
    {
        $value = array_filter(['urls' => self::entries($urls), 'sitemaps' => self::entries($sitemaps)]);
        $projectConfig = Craft::$app->getProjectConfig();
        $path = self::CUSTOM_CONFIG_KEY . '.' . $siteUid;
        if ($value === []) {
            $projectConfig->remove($path, 'Remove custom sitemap URLs');
            if (empty($projectConfig->get(self::CUSTOM_CONFIG_KEY))) {
                $projectConfig->remove(self::CUSTOM_CONFIG_KEY);
            }
        } else {
            $projectConfig->set($path, $value, 'Update custom sitemap URLs');
        }
    }

    /**
     * Rows as stored: url and an optional lastmod, blank rows dropped.
     *
     * @param array<array-key, mixed> $rows
     * @return list<array{url: string, lastmod?: string}>
     */
    public static function entries(array $rows): array
    {
        $entries = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $url = is_string($row['url'] ?? null) ? trim($row['url']) : '';
            $lastmod = is_string($row['lastmod'] ?? null) ? trim($row['lastmod']) : '';
            if ($url === '' && $lastmod === '') {
                continue;
            }
            $entries[] = $lastmod !== '' ? ['url' => $url, 'lastmod' => $lastmod] : ['url' => $url];
        }

        return $entries;
    }

    /**
     * Custom URLs changed (saved here, or applied from project config): the
     * site's sitemaps are rebuilt, and new or redated URLs go to IndexNow.
     */
    public function handleChangedCustom(ConfigEvent $event): void
    {
        $site = Sites::byUid((string)($event->tokenMatches[0] ?? ''));
        if ($site === null) {
            return;
        }
        $this->invalidate((int)$site->id);

        $baseUrl = $site->getBaseUrl();
        if ($baseUrl === null) {
            return;
        }
        $rowsOf = static function(mixed $value) use ($baseUrl): array {
            $rows = [];
            foreach (CustomUrls::rows(self::entries(is_array($value) ? ($value['urls'] ?? []) : []), $baseUrl) as $row) {
                $rows[$row->loc] = $row->lastModified?->format('Y-m-d');
            }

            return $rows;
        };
        $before = $rowsOf($event->oldValue);
        $after = $rowsOf($event->newValue);
        $indexNow = Plugin::getInstance()->getIndexNow();
        $indexNow->collecting(function() use ($before, $after, $indexNow, $site): void {
            foreach ($after as $url => $lastmod) {
                if (!array_key_exists($url, $before) || $before[$url] !== $lastmod) {
                    $indexNow->pageChanged((int)$site->id, $url, new DateTimeImmutable());
                }
            }
            foreach (array_diff_key($before, $after) as $url => $lastmod) {
                $indexNow->pageRemoved((int)$site->id, $url);
            }
        });
    }

    /**
     * The rows of a site's custom sitemap file: its custom URLs, those
     * modules add (EVENT_REGISTER_URLS), then its listed pages without an
     * entry (see TemplatePages).
     *
     * @return list<SitemapRow>
     */
    public function customRows(Site $site): array
    {
        $baseUrl = $site->getBaseUrl();
        if ($baseUrl === null) {
            return [];
        }
        $entries = $this->custom($site->uid)['urls'];
        if ($this->hasEventHandlers(self::EVENT_REGISTER_URLS)) {
            $event = new RegisterSitemapUrlsEvent(['site' => $site]);
            $this->trigger(self::EVENT_REGISTER_URLS, $event);
            foreach ($event->urls as $added) {
                if (!is_array($added) || !is_string($added['url'] ?? null)) {
                    continue;
                }
                $lastmod = $added['lastmod'] ?? null;
                $entries[] = ['url' => $added['url'], 'lastmod' => $lastmod instanceof DateTimeInterface ? $lastmod->format('Y-m-d') : (is_string($lastmod) ? $lastmod : '')];
            }
        }

        $rows = [];
        foreach ([...CustomUrls::rows($entries, $baseUrl), ...Plugin::getInstance()->getTemplatePages()->sitemapRows($site)] as $row) {
            // One entered by hand can have a date: it stays.
            $rows[rtrim($row->loc, '/')] ??= $row;
        }

        return array_values($rows);
    }

    /** One page of the custom sitemap file, or null when it doesn't exist. */
    public function customFileXml(Site $site, int $page): ?string
    {
        if ($page < 1) {
            return null;
        }

        return $this->cached($site, "custom:{$page}", function() use ($site, $page): ?string {
            $rows = array_slice($this->customRows($site), ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);

            return $rows === [] ? null : (new SitemapXml())->urlset($rows);
        });
    }

    /** One sitemap file, e.g. ("entries-blog", 1), or null when it doesn't exist. */
    public function fileXml(Site $site, string $name, int $page): ?string
    {
        $groupKey = $this->groupKeyForName($name);
        if ($groupKey === null || $page < 1) {
            return null;
        }

        return $this->cached($site, "file:{$groupKey}:{$page}", function() use ($site, $groupKey, $page): ?string {
            $rows = $this->rows($site, $groupKey, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);

            return $rows === [] ? null : (new SitemapXml())->urlset(array_column($rows, 'row'));
        });
    }

    /**
     * The listed groups in a site, for the index and the CP viewer.
     *
     * @return list<array{key: string, name: string, label: string, count: int, pages: int, lastModified: ?DateTimeImmutable, urls: list<string>}>
     */
    public function groups(Site $site): array
    {
        // Counted from the group index alone, and cached like the files:
        // llms.txt needs the counts on every request.
        $results = $this->remember($site, 'groups', fn(): array => (new Query())
            ->select(['groupKey', 'count' => 'COUNT(*)', 'lastModified' => 'MAX([[lastModified]])'])
            ->from(Table::SITEMAP_ROWS)
            ->where(['siteId' => $site->id])
            ->andWhere($this->liveCondition())
            ->groupBy(['groupKey'])
            ->all());

        $groups = [];
        foreach ($results as $result) {
            $key = (string)$result['groupKey'];
            $name = $this->nameForGroupKey($key);
            if ($name === null) {
                continue; // section or group deleted; its rows go when its elements do
            }
            $count = (int)$result['count'];
            $pages = (int)ceil($count / self::PAGE_SIZE);
            $groups[] = [
                'key' => $key,
                'name' => $name,
                'label' => $this->labelForGroupKey($key),
                'count' => $count,
                'pages' => $pages,
                'lastModified' => self::date($result['lastModified']),
                'urls' => array_map(
                    static fn(int $page): string => UrlHelper::siteUrl("sitemaps/{$name}-{$page}.xml", null, null, $site->id),
                    range(1, $pages),
                ),
            ];
        }

        usort($groups, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $groups;
    }

    /**
     * Listed rows of one group, in element order (new pages go last, so
     * earlier files rarely change).
     *
     * @return list<array{elementId: int, row: SitemapRow}>
     */
    public function rows(Site $site, string $groupKey, int $offset, int $limit): array
    {
        // Page through the group index alone, then load just this page's
        // rows: skipping rows by offset would read every row before it.
        $elementIds = (new Query())
            ->select(['elementId'])
            ->from(Table::SITEMAP_ROWS)
            ->where(['siteId' => $site->id, 'groupKey' => $groupKey])
            ->andWhere($this->liveCondition())
            ->orderBy(['elementId' => SORT_ASC])
            ->offset($offset)
            ->limit($limit)
            ->column();
        if ($elementIds === []) {
            return [];
        }

        $results = (new Query())
            ->select(['elementId', 'row', 'lastModified'])
            ->from(Table::SITEMAP_ROWS)
            ->where(['siteId' => $site->id, 'elementId' => $elementIds])
            ->orderBy(['elementId' => SORT_ASC])
            ->all();

        $rows = [];
        foreach ($results as $result) {
            $data = self::decodeRow($result['row']);
            $row = $data !== null ? SitemapRow::fromArray($data) : null;
            if ($row !== null) {
                $rows[] = [
                    'elementId' => (int)$result['elementId'],
                    'row' => $row->withLastModified(self::date($result['lastModified'])),
                ];
            }
        }

        return $rows;
    }

    public function groupKeyForName(string $name): ?string
    {
        if (!preg_match('/^(' . self::NAME_PREFIXES . '|' . PageSources::handlePattern() . ')-([A-Za-z0-9_]+)$/', $name, $match)) {
            return null;
        }

        return match ($match[1]) {
            'entries' => ($section = Craft::$app->getEntries()->getSectionByHandle($match[2])) ? 'section:' . $section->uid : null,
            'categories' => ($group = Craft::$app->getCategories()->getGroupByHandle($match[2])) ? 'categoryGroup:' . $group->uid : null,
            'type' => 'elementType:' . $match[2],
            default => ($group = PageSources::byHandle($match[1])?->groupByHandle($match[2])) ? $group->source->kind() . ':' . $group->uid : null,
        };
    }

    private function nameForGroupKey(string $key): ?string
    {
        [$kind, $id] = explode(':', $key, 2) + [1 => ''];

        return match ($kind) {
            'section' => ($section = Craft::$app->getEntries()->getSectionByUid($id)) ? 'entries-' . $section->handle : null,
            'categoryGroup' => ($group = Craft::$app->getCategories()->getGroupByUid($id)) ? 'categories-' . $group->handle : null,
            'elementType' => 'type-' . $id,
            default => ($group = PageSources::byKind($kind)?->groupByUid($id)) ? $group->source->handle() . '-' . $group->handle : null,
        };
    }

    private function labelForGroupKey(string $key): string
    {
        [$kind, $id] = explode(':', $key, 2) + [1 => ''];

        return match ($kind) {
            'section' => Craft::$app->getEntries()->getSectionByUid($id)?->getUiLabel() ?? $id,
            'categoryGroup' => Craft::$app->getCategories()->getGroupByUid($id)?->name ?? $id,
            'elementType' => ucfirst($id),
            default => PageSources::byKind($kind)?->groupByUid($id)?->name ?? $id,
        };
    }

    private static function groupKey(Element $element): string
    {
        if ($element instanceof Entry && ($section = $element->getSection()) !== null) {
            return 'section:' . $section->uid;
        }
        if ($element instanceof Category) {
            return 'categoryGroup:' . $element->getGroup()->uid;
        }
        $group = PageSources::groupOf($element);
        if ($group !== null) {
            return $group->source->kind() . ':' . $group->uid;
        }

        return 'elementType:' . preg_replace('/[^A-Za-z0-9_]/', '', $element::refHandle() ?? 'element');
    }

    /** Enabled, and enabled in this site. The schedule is checked when serving. */
    private function isPublished(Element $element): bool
    {
        return $element->enabled && $element->getEnabledForSite() !== false
            && (PageSources::forElement($element)?->isPublished($element) ?? true);
    }

    /** The element's post or expiry date for the database, when it has one. */
    private static function dateOf(Element $element, string $attribute): ?string
    {
        $value = $element->$attribute ?? null;

        return $value instanceof DateTimeInterface ? Db::prepareDateForDb($value) : null;
    }

    /** Live at $now (UTC, as stored), from its post and expiry dates. */
    private static function isLive(?string $postDate, ?string $expiryDate, string $now): bool
    {
        return ($postDate === null || $postDate <= $now) && ($expiryDate === null || $expiryDate > $now);
    }

    /** The SEO field's "Leave out of the sitemap", else the defaults. */
    private function isExcluded(Element $element, ?ElementSubject $subject = null): bool
    {
        return ($subject ?? new ElementSubject($element))->overrides()->excludeFromSitemap
            ?? Plugin::getInstance()->getDefaults()->excludesFromSitemap($element);
    }

    /**
     * Rows whose entry is live right now (no schedule means always).
     *
     * @param string $alias the rows table's alias in a join, if any
     */
    public function liveCondition(string $alias = ''): array
    {
        $now = Db::prepareDateForDb(new DateTime());
        $prefix = $alias !== '' ? $alias . '.' : '';

        return [
            'and',
            ['or', [$prefix . 'postDate' => null], ['<=', $prefix . 'postDate', $now]],
            ['or', [$prefix . 'expiryDate' => null], ['>', $prefix . 'expiryDate', $now]],
        ];
    }

    /** A snapshot taken before a derived file is built, kept with that file. */
    public function fileDependency(Site $site, string $extraTag): TagDependency
    {
        $this->flushStale();
        $dependency = new TagDependency(['tags' => [self::CACHE_TAG . $site->id, $extraTag]]);
        $dependency->evaluateDependency(Craft::$app->getCache());

        return $dependency;
    }

    /**
     * Caches output per site until a row changes, for at most an hour, and
     * no later than the next scheduled post or expiry in the site. Also
     * used for llms.txt, which lists the same rows.
     *
     * @param callable(): ?string $build
     */
    public function cached(Site $site, string $key, callable $build): ?string
    {
        $value = $this->remember($site, $key, $build);

        return is_string($value) ? $value : null;
    }

    /**
     * cached() for any value.
     *
     * @template T
     * @param callable(): T $build
     * @return T
     */
    private function remember(Site $site, string $key, callable $build): mixed
    {
        $this->flushStale();
        $cache = Craft::$app->getCache();
        $cacheKey = self::CACHE_TAG . $site->id . ':' . $key;
        $cached = $cache->get($cacheKey);
        if (is_array($cached) && array_key_exists('value', $cached)) {
            return $cached['value'];
        }

        $tags = TagsBefore::of([self::CACHE_TAG . $site->id]);
        $value = $build();
        $cache->set($cacheKey, ['value' => $value], $this->cacheDuration($site), $tags);

        return $value;
    }

    /** Until the next scheduled post or expiry (each one index lookup), at most an hour. */
    public function cacheDuration(Site $site): int
    {
        $now = Db::prepareDateForDb(new DateTime());
        $next = null;
        foreach (['postDate', 'expiryDate'] as $column) {
            $date = self::date((new Query())
                ->from(Table::SITEMAP_ROWS)
                ->where(['siteId' => $site->id])
                ->andWhere(['>', $column, $now])
                ->min("[[{$column}]]"));
            if ($date !== null && ($next === null || $date < $next)) {
                $next = $date;
            }
        }

        if ($next === null) {
            return self::CACHE_DURATION;
        }

        return max(1, min(self::CACHE_DURATION, $next->getTimestamp() - time() + 1));
    }

    /**
     * Drops a site's cached sitemaps and llms.txt, e.g. when the URLs a
     * module adds with EVENT_REGISTER_URLS change.
     */
    public function invalidate(int $siteId): void
    {
        unset($this->staleSites[$siteId]);
        TagDependency::invalidate(Craft::$app->getCache(), self::CACHE_TAG . $siteId);
    }

    /**
     * Drops a site's cached files (every site's with null) once, at the end
     * of the request or before a queue worker's next job: deleting
     * thousands of pages writes the cache once per site.
     */
    public function invalidateLater(?int $siteId = null): void
    {
        $siteIds = $siteId === null ? Craft::$app->getSites()->getAllSiteIds(true) : [$siteId];
        foreach ($siteIds as $id) {
            $this->staleSites[(int)$id] = true;
        }
        if (!$this->staleRegistered) {
            $this->staleRegistered = true;
            Craft::$app->on(Application::EVENT_AFTER_REQUEST, fn() => $this->flushStale());
            Craft::$app->getQueue()->on(CliQueue::EVENT_WORKER_LOOP, fn() => $this->flushStale());
        }
    }

    /** Drops what invalidateLater() is holding, now. */
    public function flushStale(): void
    {
        foreach (array_keys($this->staleSites) as $siteId) {
            $this->invalidate($siteId);
        }
    }

    /**
     * Drops every site's cached sitemaps and llms.txt: when a section or
     * category group changes (names, files), or a page is deleted for good
     * (its rows go with it, before anything here hears of it).
     */
    public function invalidateAll(): void
    {
        foreach (Craft::$app->getSites()->getAllSiteIds(true) as $siteId) {
            $this->invalidate((int)$siteId);
        }
    }

    /**
     * A stored row's data: JSON text or, on some drivers, already decoded.
     *
     * @return array<array-key, mixed>|null
     */
    private static function decodeRow(mixed $stored): ?array
    {
        $data = is_string($stored) ? Json::decodeIfJson($stored) : $stored;

        return is_array($data) ? $data : null;
    }

    /** Dates are stored in UTC. */
    private static function date(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}
