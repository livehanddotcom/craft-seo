<?php

namespace livehand\seo\services;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use DateTime;
use livehand\seo\db\Table;
use livehand\seo\helpers\Inserts;
use livehand\seo\helpers\RedirectSnapshot;
use livehand\seo\engine\Checks\CanonicalTarget;
use livehand\seo\engine\Checks\Catalog;
use livehand\seo\engine\Checks\Finding;
use livehand\seo\engine\Checks\PageChecks;
use livehand\seo\engine\Checks\Severity;
use livehand\seo\engine\Document\SeoDocument;
use livehand\seo\engine\Redirect\Redirect;
use livehand\seo\engine\Redirect\RedirectPath;
use livehand\seo\engine\Redirect\RedirectStore;
use livehand\seo\engine\Resolve\Resolution;
use livehand\seo\Feature;
use livehand\seo\Plugin;
use livehand\seo\subjects\TemplatePage;
use yii\queue\cli\Queue as CliQueue;
use yii\base\Application;
use yii\base\Component;
use yii\caching\TagDependency;

/**
 * SEO checks on pages (see the engine's PageChecks): findings are stored
 * when a page's SEO is computed (on save, in the queue), so the issues list
 * is a plain query. Duplicate titles and descriptions compare pages, so
 * they're worked out when asked for, from keys stored with each page
 * (an indexed GROUP BY), and are never stale.
 *
 * Canonical URLs that lead nowhere or redirect depend on other pages and
 * on redirects too. For one page (the SEO field) they're checked live; for
 * the issues list, every stored "points elsewhere" finding is checked once
 * per distinct URL, and the result is cached until a page, a redirect or a
 * page's canonical changes.
 */
class Findings extends Component
{
    /** Site-wide checks, by the document column holding their key. */
    public const DUPLICATE_CHECKS = [
        'title.duplicate' => 'titleKey',
        'description.duplicate' => 'descriptionKey',
    ];

    /** Site-wide checks of canonical URLs against other pages and redirects. */
    public const CANONICAL_CHECKS = ['canonical.broken', 'canonical.redirects'];

    /** Issue counts on the SEO issues screen: dropped when findings or pages' titles change. */
    private const COUNTS_TAG = 'livehand-seo:findings-counts';
    private const COUNTS_CACHE_KEY = 'livehand-seo:findings-counts';
    private const COUNTS_CACHE_SECONDS = 3600;

    /** Dropped when a page's canonical URL changes; pages and redirects use RedirectChecks::CACHE_TAG. */
    public const CANONICAL_TAG = 'livehand-seo:canonical-targets';
    private const CANONICAL_CACHE_KEY = 'livehand-seo:canonical-targets';
    private const CANONICAL_CACHE_SECONDS = 3600;

    private const SEVERITY_ORDER = [
        Severity::Critical->value => 0,
        Severity::Warning->value => 1,
        Severity::Opportunity->value => 2,
        Severity::Info->value => 3,
    ];

    public function isChecking(): bool
    {
        return Plugin::getInstance()->hasFeature(Feature::LocalChecks);
    }

    /**
     * What a page's facts columns hold, for duplicate checks.
     *
     * @return array{indexable: bool, titleKey: string|null, descriptionKey: string|null}
     */
    public static function facts(SeoDocument $document, ?string $url): array
    {
        return [
            'indexable' => PageChecks::isIndexable($document, $url),
            'titleKey' => PageChecks::duplicateKey($document->title),
            'descriptionKey' => PageChecks::duplicateKey($document->description),
        ];
    }

    /** Columns store() compares; Documents loads them for many pages at once. */
    public const STORED_COLUMNS = ['elementId', 'siteId', 'checkId', 'severity', 'evidence', 'effort', 'payload'];

    /**
     * Checks a page and stores what it finds, replacing its earlier
     * findings. Unchanged findings are left as they are (one read, no
     * writes), so a rebuild that changes nothing doesn't rewrite them and
     * each keeps the date it was first detected.
     *
     * @param list<array<string, mixed>>|null $existing the page's stored findings
     *     (STORED_COLUMNS), if already loaded
     * @param array{missing?: list<string>, noAltField?: list<string>} $altGaps
     *     the page's content images without alt text (ElementSubject::altGaps())
     * @param array{description?: string, image?: string} $fields the fields its
     *     defaults take these from (Defaults::sourceFields())
     */
    public function store(int $elementId, int $siteId, Resolution $resolution, ?string $url, ?array $existing = null, array $altGaps = [], array $fields = []): void
    {
        $page = ['elementId' => $elementId, 'siteId' => $siteId];
        $findings = $this->isChecking() ? PageChecks::run($resolution, $url, $altGaps, $fields) : [];
        $existing ??= (new Query())
            ->select(self::STORED_COLUMNS)
            ->from(Table::FINDINGS)
            ->where($page)
            ->all();

        $before = array_map(static fn(array $row): string => self::fingerprint(
            (string)$row['checkId'], (string)$row['severity'], (string)$row['evidence'], (string)$row['effort'],
            is_string($row['payload']) ? Json::decodeIfJson($row['payload']) : $row['payload'],
        ), $existing);
        $after = array_map(static fn(Finding $finding): string => self::fingerprint(
            $finding->id, $finding->severity->value, $finding->evidence->value, $finding->effort->value, $finding->data,
        ), $findings);
        sort($before);
        sort($after);
        if ($before === $after) {
            return;
        }
        self::countsChanged();

        $hadCanonical = in_array('canonical.elsewhere', array_column($existing, 'checkId'), true);
        $hasCanonical = array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'canonical.elsewhere') !== [];
        if ($hadCanonical || $hasCanonical) {
            // Once the rows are written, so nothing is cached from before.
            Inserts::afterWrite('findings:canonical', static fn() => TagDependency::invalidate(Craft::$app->getCache(), self::CANONICAL_TAG));
        }
        if ($existing !== []) {
            Inserts::delete(Table::FINDINGS, $page);
        }
        if ($findings === []) {
            return;
        }
        $now = Db::prepareDateForDb(new DateTime());
        $rows = array_map(static fn(Finding $finding): array => [
            $siteId, $elementId, $finding->id, $finding->severity->value, $finding->evidence->value, $finding->effort->value, $finding->data, $now,
        ], $findings);
        // Two requests storing the same page at once both write: the second's rows are dropped.
        Inserts::addMany(Table::FINDINGS, ['siteId', 'elementId', 'checkId', 'severity', 'evidence', 'effort', 'payload', 'detectedAt'], $rows, ignoreDuplicates: true);
    }

    /** One finding as comparable text: stored and freshly checked findings compare equal when they match. */
    private static function fingerprint(string $checkId, string $severity, string $evidence, string $effort, mixed $data): string
    {
        return Json::encode([$checkId, $severity, $evidence, $effort, self::sortKeys($data)]);
    }

    /** JSON columns may come back with keys in another order. */
    private static function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sortKeys(...), $value);
    }

    public function forget(int $elementId, int $siteId): void
    {
        if (Db::delete(Table::FINDINGS, ['elementId' => $elementId, 'siteId' => $siteId]) > 0) {
            self::countsChanged();
        }
    }

    /**
     * Everything the checks find on a page as it is now (a draft included),
     * duplicates too, most serious first. Nothing is stored.
     *
     * @param array{description?: string, image?: string} $fields see store()
     * @return list<Finding>
     */
    public function forPage(Resolution $resolution, ?string $url, int $siteId, ?int $canonicalId, array $fields = []): array
    {
        if (!$this->isChecking()) {
            return [];
        }
        $findings = $this->withCanonicalTarget(PageChecks::run($resolution, $url, fields: $fields));
        $facts = self::facts($resolution->document, $url);
        if ($facts['indexable']) {
            foreach (self::DUPLICATE_CHECKS as $id => $column) {
                $count = $facts[$column] !== null ? $this->sharingCount($column, $facts[$column], $siteId, $canonicalId) : 0;
                if ($count > 0) {
                    $findings[] = Finding::of($id, ['count' => $count]);
                }
            }
        }

        return self::sorted($findings);
    }

    /**
     * A page whose canonical URL points elsewhere: also whether that leads anywhere.
     *
     * @param list<Finding> $findings
     * @return list<Finding>
     */
    private function withCanonicalTarget(array $findings): array
    {
        foreach ($findings as $finding) {
            if ($finding->id === 'canonical.elsewhere' && is_string($finding->data['canonical'] ?? null)) {
                $target = $this->checkCanonical($finding->data['canonical']);
                if ($target !== null) {
                    $findings[] = $target;
                }
            }
        }

        return $findings;
    }

    // Pages without an entry -------------------------------------------------

    /**
     * What the checks find on the listed pages without an entry (see
     * TemplatePages), most serious first. Worked out when somebody looks and
     * never stored: there are few of them, and what's on them can change
     * without a save.
     *
     * @return list<array{page: TemplatePage, findings: list<Finding>}>
     */
    public function onTemplatePages(?int $siteId = null): array
    {
        return $this->isChecking() ? $this->checkTemplatePages($this->templatePages($siteId)) : [];
    }

    /**
     * The same for one page, with the values somebody just entered.
     *
     * @return list<Finding>
     */
    public function ofTemplatePage(TemplatePage $page, Resolution $resolution): array
    {
        $others = array_filter(
            $this->templatePages($page->siteId),
            static fn(array $other): bool => $other['page']->uri !== $page->uri,
        );
        $checked = $this->checkTemplatePages([...array_values($others), ['page' => $page, 'resolution' => $resolution]]);

        return $checked[array_key_last($checked)]['findings'];
    }

    /**
     * Those that have one issue.
     *
     * @return list<array{page: TemplatePage, data: array<string, mixed>}>
     */
    public function templatePagesWith(string $checkId, ?int $siteId): array
    {
        $rows = [];
        foreach ($this->onTemplatePages($siteId) as ['page' => $page, 'findings' => $findings]) {
            foreach ($findings as $finding) {
                if ($finding->id === $checkId) {
                    $rows[] = ['page' => $page, 'data' => $finding->data];
                }
            }
        }

        return $rows;
    }

    /** @return list<array{page: TemplatePage, resolution: Resolution}> */
    private function templatePages(?int $siteId): array
    {
        $documents = Plugin::getInstance()->getDocuments();
        $out = [];
        foreach (Plugin::getInstance()->getTemplatePages()->findable($siteId) as $page) {
            $site = Craft::$app->getSites()->getSiteById($page->siteId, true);
            if ($site !== null) {
                $out[] = ['page' => $page, 'resolution' => $documents->resolvePage($site, $page)];
            }
        }

        return $out;
    }

    /**
     * Checks pages without an entry, against each other and the stored pages.
     *
     * @param list<array{page: TemplatePage, resolution: Resolution}> $pages
     * @return list<array{page: TemplatePage, findings: list<Finding>}>
     */
    private function checkTemplatePages(array $pages): array
    {
        // How many pages have each title and description, by site and column.
        $sharing = $keys = [];
        foreach ($pages as $i => ['page' => $page, 'resolution' => $resolution]) {
            $facts = self::facts($resolution->document, TemplatePages::url($page));
            foreach (self::DUPLICATE_CHECKS as $id => $column) {
                if ($facts['indexable'] && $facts[$column] !== null && TemplatePages::isWorthChecking($page, $id)) {
                    $keys[$i][$id] = [$page->siteId, $column, $facts[$column]];
                    $sharing[$page->siteId][$column][$facts[$column]] = ($sharing[$page->siteId][$column][$facts[$column]] ?? 0) + 1;
                }
            }
        }
        foreach ($sharing as $siteId => $columns) {
            foreach ($columns as $column => $counts) {
                $stored = (new Query())
                    ->select([$column, 'count' => 'COUNT(*)'])
                    ->from(Table::DOCUMENTS)
                    ->where([$column => array_map('strval', array_keys($counts)), 'siteId' => $siteId, 'indexable' => true])
                    ->groupBy([$column])
                    ->pairs();
                foreach ($stored as $key => $count) {
                    $sharing[$siteId][$column][$key] += (int)$count;
                }
            }
        }

        $out = [];
        foreach ($pages as $i => ['page' => $page, 'resolution' => $resolution]) {
            $findings = $this->withCanonicalTarget(PageChecks::run($resolution, TemplatePages::url($page)));
            foreach ($keys[$i] ?? [] as $id => [$siteId, $column, $key]) {
                if ($sharing[$siteId][$column][$key] > 1) {
                    $value = $column === 'titleKey' ? $resolution->document->title : $resolution->document->description;
                    $findings[] = Finding::of($id, ['count' => $sharing[$siteId][$column][$key] - 1, 'value' => (string)$value]);
                }
            }
            $findings = array_filter($findings, static fn(Finding $finding): bool => TemplatePages::isWorthChecking($page, $finding->id));
            // There's no entry to look at: the advice says something else then.
            $out[] = ['page' => $page, 'findings' => self::sorted(array_values(array_map(
                static fn(Finding $finding): Finding => Finding::of($finding->id, $finding->data + ['noEntry' => true]),
                $findings,
            )))];
        }

        return $out;
    }

    /**
     * How many pages have each issue, most serious first. Listed pages
     * without an entry count too.
     *
     * @return array<string, int>
     */
    public function counts(?int $siteId = null): array
    {
        // A page changed earlier in this request: don't serve old canonical counts.
        Plugin::getInstance()->getRedirectChecks()->flushPending();
        self::flushCounts();
        $key = self::COUNTS_CACHE_KEY . ':' . ($siteId ?? 'all') . ':' . (Plugin::getInstance()->getRedirects()->isServing() ? 'served' : 'off');

        return Craft::$app->getCache()->getOrSet(
            $key,
            fn(): array => $this->countNow($siteId),
            self::COUNTS_CACHE_SECONDS,
            // Pages without an entry follow the site's defaults without being stored again.
            new TagDependency(['tags' => [self::COUNTS_TAG, RedirectChecks::CACHE_TAG, self::CANONICAL_TAG, Documents::PAGE_HEAD_TAG]]),
        );
    }

    /**
     * Stored findings or pages' titles and descriptions changed: the
     * cached counts go once the rows are written.
     */
    public static function countsChanged(): void
    {
        // Once per batch, request or worker loop, not once per page: a bulk
        // delete changes thousands. counts() reads them fresh before then.
        Inserts::afterWrite('findings:counts', static function(): void {
            if (self::$countsPending) {
                return;
            }
            self::$countsPending = true;
            if (!self::$countsFlushRegistered) {
                self::$countsFlushRegistered = true;
                Craft::$app->on(Application::EVENT_AFTER_REQUEST, [self::class, 'flushCounts']);
                Craft::$app->getQueue()->on(CliQueue::EVENT_WORKER_LOOP, [self::class, 'flushCounts']);
                // A request that ends in an uncaught error exits without
                // EVENT_AFTER_REQUEST; the counts must still go.
                register_shutdown_function([self::class, 'flushCounts']);
            }
        });
    }

    /** Drops the cached counts now if a change is waiting to. */
    public static function flushCounts(): void
    {
        if (self::$countsPending) {
            self::$countsPending = false;
            TagDependency::invalidate(Craft::$app->getCache(), self::COUNTS_TAG);
        }
    }

    private static bool $countsPending = false;

    private static bool $countsFlushRegistered = false;

    /** @return array<string, int> */
    private function countNow(?int $siteId): array
    {
        $counts = (new Query())
            ->select(['checkId', 'count' => 'COUNT(*)'])
            ->from(Table::FINDINGS)
            ->andFilterWhere(['siteId' => $siteId])
            ->groupBy(['checkId'])
            ->pairs();
        foreach (self::DUPLICATE_CHECKS as $id => $column) {
            $counts[$id] = (int)(new Query())->from(['groups' => $this->duplicateGroups($column, $siteId)])->sum('[[count]]');
        }
        foreach ($this->canonicalReport() as $entry) {
            if ($siteId === null || $entry['siteId'] === $siteId) {
                $counts[$entry['checkId']] = ($counts[$entry['checkId']] ?? 0) + 1;
            }
        }
        foreach ($this->onTemplatePages($siteId) as $checked) {
            foreach ($checked['findings'] as $finding) {
                $counts[$finding->id] = (int)($counts[$finding->id] ?? 0) + 1;
            }
        }
        $counts = array_filter(array_map('intval', $counts));
        $known = array_intersect_key($counts, Catalog::all());
        uksort($known, static fn(string $a, string $b): int => self::rank($a) <=> self::rank($b));

        return $known;
    }

    /**
     * The issues each of these pages in a site has, most serious first:
     * stored checks and duplicate titles and descriptions.
     *
     * @param list<int> $elementIds
     * @return array<int, list<string>> by element ID
     */
    public function forPages(array $elementIds, int $siteId): array
    {
        if ($elementIds === []) {
            return [];
        }
        $out = [];
        $rows = (new Query())->select(['elementId', 'checkId'])->from(Table::FINDINGS)->where(['siteId' => $siteId, 'elementId' => $elementIds])->all();
        foreach ($rows as $row) {
            $out[(int)$row['elementId']][] = (string)$row['checkId'];
        }
        foreach (self::DUPLICATE_CHECKS as $id => $column) {
            $ids = (new Query())
                ->select(['d.elementId'])
                ->from(['d' => Table::DOCUMENTS])
                ->innerJoin(['groups' => $this->duplicateGroups($column, $siteId)], "[[groups.key]] = [[d.{$column}]] AND [[groups.siteId]] = [[d.siteId]]")
                ->where(['d.indexable' => true, 'd.siteId' => $siteId, 'd.elementId' => $elementIds])
                ->column();
            foreach ($ids as $elementId) {
                $out[(int)$elementId][] = $id;
            }
        }
        foreach ($out as $elementId => $checks) {
            $checks = array_values(array_intersect(array_unique($checks), array_keys(Catalog::all())));
            usort($checks, static fn(string $a, string $b): int => self::rank($a) <=> self::rank($b));
            $out[$elementId] = $checks;
        }

        return $out;
    }

    /** How many pages have been checked: those with their SEO computed, and the listed ones without an entry. */
    public function checkedCount(?int $siteId = null): int
    {
        return (int)(new Query())->from(Table::DOCUMENTS)->andFilterWhere(['siteId' => $siteId])->count()
            + count(Plugin::getInstance()->getTemplatePages()->findable($siteId));
    }

    /**
     * The pages with one issue, a page of them at a time. A limit of 0
     * gives just the total. Those without an entry are in templatePagesWith().
     *
     * @return array{total: int, rows: list<array{elementId: int, siteId: int, data: array<string, mixed>}>}
     */
    public function pages(string $checkId, ?int $siteId, int $offset, int $limit): array
    {
        if (in_array($checkId, self::CANONICAL_CHECKS, true)) {
            $rows = array_values(array_filter(
                $this->canonicalReport(),
                static fn(array $entry): bool => $entry['checkId'] === $checkId && ($siteId === null || $entry['siteId'] === $siteId),
            ));
            $rows = array_map(static fn(array $entry): array => ['elementId' => $entry['elementId'], 'siteId' => $entry['siteId'], 'data' => $entry['data']], $rows);

            return ['total' => count($rows), 'rows' => $limit === 0 ? [] : array_slice($rows, $offset, $limit)];
        }

        if (isset(self::DUPLICATE_CHECKS[$checkId])) {
            $column = self::DUPLICATE_CHECKS[$checkId];
            $query = (new Query())
                ->select(['d.elementId', 'd.siteId', 'd.document', 'groups.count'])
                ->from(['d' => Table::DOCUMENTS])
                ->innerJoin(['groups' => $this->duplicateGroups($column, $siteId)], "[[groups.key]] = [[d.{$column}]] AND [[groups.siteId]] = [[d.siteId]]")
                ->where(['d.indexable' => true])
                // Pages sharing a value are listed together.
                ->orderBy(['groups.count' => SORT_DESC, "d.{$column}" => SORT_ASC, 'd.elementId' => SORT_ASC]);
            $total = (int)$query->count();
            if ($limit === 0) {
                return ['total' => $total, 'rows' => []];
            }
            $field = $checkId === 'title.duplicate' ? 'title' : 'description';
            $rows = array_map(static function(array $row) use ($field): array {
                $document = Documents::unpackDocumentData($row['document']);

                return [
                    'elementId' => (int)$row['elementId'],
                    'siteId' => (int)$row['siteId'],
                    'data' => ['count' => (int)$row['count'] - 1, 'value' => is_array($document) ? (string)($document[$field] ?? '') : ''],
                ];
            }, $query->offset($offset)->limit($limit)->all());

            return ['total' => $total, 'rows' => $rows];
        }

        $query = (new Query())
            ->select(['elementId', 'siteId', 'payload'])
            ->from(Table::FINDINGS)
            ->where(['checkId' => $checkId])
            ->andFilterWhere(['siteId' => $siteId])
            ->orderBy(['siteId' => SORT_ASC, 'elementId' => SORT_ASC]);
        $total = (int)$query->count();
        if ($limit === 0) {
            return ['total' => $total, 'rows' => []];
        }
        $rows = array_map(static function(array $row): array {
            $data = is_string($row['payload']) ? json_decode($row['payload'], true) : $row['payload'];

            return ['elementId' => (int)$row['elementId'], 'siteId' => (int)$row['siteId'], 'data' => is_array($data) ? $data : []];
        }, $query->offset($offset)->limit($limit)->all());

        return ['total' => $total, 'rows' => $rows];
    }

    /**
     * Whether a canonical URL on the site's own addresses leads to a live
     * page (see CanonicalTarget). Redirects only count while they're served.
     */
    public function checkCanonical(string $canonical, ?RedirectStore $store = null): ?Finding
    {
        $plugin = Plugin::getInstance();
        $redirects = $plugin->getRedirects();
        $store ??= $redirects->store();
        $store = $redirects->isServing() ? $store : self::pagesOnly($store);
        $checks = $plugin->getRedirectChecks();

        return CanonicalTarget::check($canonical, self::siteUrls(), $store, static fn(string $path, string $siteId): bool => $checks->answers($path, $siteId));
    }

    /**
     * Pages whose canonical URL leads nowhere or redirects, ordered by site
     * and element. Each distinct URL is checked once; cached until a page,
     * a redirect or a page's canonical changes.
     *
     * @return list<array{elementId: int, siteId: int, checkId: string, data: array<string, mixed>}>
     */
    public function canonicalReport(): array
    {
        if (!$this->isChecking()) {
            return [];
        }
        // A page changed earlier in this request: don't serve the old report.
        Plugin::getInstance()->getRedirectChecks()->flushPending();
        // Whether redirects are served changes the answer, without a page or redirect changing.
        $key = self::CANONICAL_CACHE_KEY . ':' . (Plugin::getInstance()->getRedirects()->isServing() ? 'served' : 'off');

        return Craft::$app->getCache()->getOrSet($key, function(): array {
            $pages = [];
            $rows = (new Query())
                ->select(['elementId', 'siteId', 'payload'])
                ->from(Table::FINDINGS)
                ->where(['checkId' => 'canonical.elsewhere'])
                ->orderBy(['siteId' => SORT_ASC, 'elementId' => SORT_ASC]);
            foreach ($rows->each() as $row) {
                /** @var array<string, mixed> $row */
                $data = is_string($row['payload']) ? json_decode($row['payload'], true) : $row['payload'];
                $canonical = is_array($data) ? ($data['canonical'] ?? null) : null;
                if (is_string($canonical) && $canonical !== '') {
                    $pages[] = [(int)$row['elementId'], (int)$row['siteId'], $canonical];
                }
            }
            if ($pages === []) {
                return [];
            }

            // Every redirect and every page the canonical URLs name, loaded
            // in a few queries rather than a few per URL.
            $store = new RedirectSnapshot(
                (new Query())->from(Table::REDIRECTS)->where(['enabled' => true])->orderBy(['id' => SORT_ASC])->all(),
            );
            $paths = [];
            foreach ($pages as [, , $canonical]) {
                $path = parse_url($canonical, PHP_URL_PATH);
                if (is_string($path)) {
                    $paths[$path] = true;
                }
            }
            $store->preloadPages(array_map('strval', array_keys($paths)));

            $byUrl = [];
            $report = [];
            foreach ($pages as [$elementId, $siteId, $canonical]) {
                if (!array_key_exists($canonical, $byUrl)) {
                    $byUrl[$canonical] = $this->checkCanonical($canonical, $store);
                }
                $finding = $byUrl[$canonical];
                if ($finding !== null) {
                    $report[] = ['elementId' => $elementId, 'siteId' => $siteId, 'checkId' => $finding->id, 'data' => $finding->data];
                }
            }

            return $report;
        }, self::CANONICAL_CACHE_SECONDS, new TagDependency(['tags' => [RedirectChecks::CACHE_TAG, self::CANONICAL_TAG]]));
    }

    /** @return array<int, string> the base URL of each site visitors can open, where it's a full URL */
    public static function siteUrls(): array
    {
        $urls = [];
        foreach (Craft::$app->getSites()->getAllSites(false) as $site) {
            $url = $site->hasUrls ? $site->getBaseUrl() : null;
            if ($url !== null && RedirectPath::isAbsolute($url)) {
                $urls[(int)$site->id] = $url;
            }
        }

        return $urls;
    }

    /** The store, with no redirects: for when redirects aren't served. */
    private static function pagesOnly(RedirectStore $store): RedirectStore
    {
        return new class($store) implements RedirectStore {
            public function __construct(private readonly RedirectStore $store)
            {
            }

            public function find(string $path, ?string $siteId): ?Redirect
            {
                return null;
            }

            public function elementUrl(string $elementId, ?string $siteId): ?string
            {
                return $this->store->elementUrl($elementId, $siteId);
            }

            public function hasPage(string $path, ?string $siteId): bool
            {
                return $this->store->hasPage($path, $siteId);
            }

            public function pageStays(string $path, ?string $siteId): bool
            {
                return $this->store->pageStays($path, $siteId);
            }

            public function pathOf(string $url, ?string $siteId): ?string
            {
                return $this->store->pathOf($url, $siteId);
            }
        };
    }

    /**
     * Other indexable pages in the site with the same title or description.
     */
    private function sharingCount(string $column, string $key, int $siteId, ?int $exceptElementId): int
    {
        return (int)(new Query())
            ->from(Table::DOCUMENTS)
            ->where([$column => $key, 'siteId' => $siteId, 'indexable' => true])
            ->andFilterWhere(['not', ['elementId' => $exceptElementId]])
            ->count();
    }

    /** Keys shared by more than one indexable page, per site, with how many share each. */
    /**
     * The element IDs of a site's pages with this issue, as a subquery to
     * filter by (no documents unpacked, no ID lists built). Null for
     * canonical checks, which aren't stored (see canonicalReport()).
     */
    public function pageIdsQuery(string $checkId, int $siteId): ?Query
    {
        if (in_array($checkId, self::CANONICAL_CHECKS, true)) {
            return null;
        }
        if (isset(self::DUPLICATE_CHECKS[$checkId])) {
            $column = self::DUPLICATE_CHECKS[$checkId];

            return (new Query())
                ->select(['d.elementId'])
                ->from(['d' => Table::DOCUMENTS])
                ->innerJoin(['groups' => $this->duplicateGroups($column, $siteId)], "[[groups.key]] = [[d.{$column}]] AND [[groups.siteId]] = [[d.siteId]]")
                ->where(['d.indexable' => true, 'd.siteId' => $siteId]);
        }

        return (new Query())
            ->select(['elementId'])
            ->from(Table::FINDINGS)
            ->where(['checkId' => $checkId, 'siteId' => $siteId]);
    }

    private function duplicateGroups(string $column, ?int $siteId): Query
    {
        return (new Query())
            ->select(['key' => $column, 'siteId', 'count' => 'COUNT(*)'])
            ->from(Table::DOCUMENTS)
            ->where(['indexable' => true])
            ->andWhere(['not', [$column => null]])
            ->andFilterWhere(['siteId' => $siteId])
            ->groupBy([$column, 'siteId'])
            ->having('COUNT(*) > 1');
    }

    /**
     * @param list<Finding> $findings
     * @return list<Finding>
     */
    private static function sorted(array $findings): array
    {
        usort($findings, static fn(Finding $a, Finding $b): int => self::rank($a->id) <=> self::rank($b->id));

        return $findings;
    }

    /** Most serious first, then in the Catalog's order. */
    private static function rank(string $id): int
    {
        $ids = array_keys(Catalog::all());
        $position = array_search($id, $ids, true);

        return self::SEVERITY_ORDER[Catalog::get($id)['severity']->value] * 1000 + ($position === false ? 999 : $position);
    }
}
