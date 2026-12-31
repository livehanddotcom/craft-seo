<?php

namespace livehand\seo\services;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\elements\Category;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\Queue;
use craft\helpers\UrlHelper;
use craft\models\Site;
use DateTime;
use DateTimeImmutable;
use livehand\seo\db\Table;
use livehand\seo\Feature;
use livehand\seo\engine\Checks\Finding;
use livehand\seo\engine\Doctor\FetchResult;
use livehand\seo\engine\Doctor\HttpsDiagnosis;
use livehand\seo\engine\Doctor\LinkDiagnosis;
use livehand\seo\engine\Doctor\PageDiagnosis;
use livehand\seo\engine\Doctor\RedirectDiagnosis;
use livehand\seo\engine\Doctor\RedirectFollower;
use livehand\seo\engine\Redirect\MatchType;
use livehand\seo\helpers\PublicTransport;
use livehand\seo\engine\Doctor\LlmsTxtDiagnosis;
use livehand\seo\engine\Doctor\RobotsTxtDiagnosis;
use livehand\seo\engine\Doctor\SafeFetcher;
use livehand\seo\engine\Doctor\SiteFileDiagnosis;
use livehand\seo\engine\Doctor\SitemapDiagnosis;
use livehand\seo\engine\Doctor\Transport;
use livehand\seo\engine\Doctor\Verdict;
use livehand\seo\engine\SiteFiles\SiteFile;
use livehand\seo\helpers\ElementUrls;
use livehand\seo\helpers\HttpTransport;
use livehand\seo\helpers\SearchAccess;
use livehand\seo\helpers\SiteContexts;
use livehand\seo\jobs\RunDoctor;
use livehand\seo\Plugin;
use livehand\seo\sources\PageSources;
use livehand\seo\subjects\TemplatePage;
use yii\base\Component;
use yii\queue\Queue as YiiQueue;

/**
 * The Doctor: fetches the live site over HTTP, as a crawler would, and
 * checks that what it serves is what the plugin outputs.
 *
 * First, from the settings alone, whether search engines may look at the
 * site at all (see SearchAccess). Then per site a sample of pages (the
 * homepage, then the most recently updated page of each section, category
 * group, product type and other page type, since templates differ by those,
 * and the pages without an entry that people added), the sitemap and
 * llms.txt. Per host it checks robots.txt and HTTPS. Only the site's own
 * URLs are requested (see SafeFetcher). Each run's report is stored; the
 * last few are kept.
 */
class Doctor extends Component
{
    public const DEFAULT_PAGES = 10;
    public const TRIGGER_CP = 'cp';
    public const TRIGGER_CONSOLE = 'console';

    /** Whether the site's own settings keep search engines away: read, not fetched. */
    public const KIND_SEARCH = 'search';
    public const KIND_PAGE = 'page';
    public const KIND_REDIRECTS = 'redirects';
    public const KIND_ROBOTS = 'robots';
    public const KIND_SITEMAP = 'sitemap';
    public const KIND_HTTPS = 'https';
    public const KIND_LLMS = 'llms';
    public const KIND_SITE_FILE = 'site-file';

    private const KEEP_RUNS = 10;
    private const JOB_CACHE_KEY = 'livehand-seo:doctor:job';
    private const LOCK = 'livehand-seo:doctor';
    private const SUMMARY_CACHE_KEY = 'livehand-seo:doctor:latest';
    private const AUTO_STARTED_CACHE_KEY = 'livehand-seo:doctor:auto-started';
    /** How old the latest report may be before the daily run starts another. */
    private const DAILY_SECONDS = 86400;

    private ?Transport $transport = null;
    private ?Transport $elsewhere = null;

    /** For tests: the client for other sites a redirect leads to (see PublicTransport). */
    public function setElsewhereTransport(?Transport $transport): void
    {
        $this->elsewhere = $transport;
    }

    /** For tests: answer requests without the network. */
    public function setTransport(?Transport $transport): void
    {
        $this->transport = $transport;
    }

    /**
     * Checks the live site and stores the report.
     *
     * @param int|null $siteId one site, or null for every site
     * @param callable(int, int, string): void|null $progress called before each URL with (done, total, label)
     * @return array<string, mixed>|null the report (see report()), or null when another run holds the lock
     */
    public function run(?int $siteId = null, int $maxPages = self::DEFAULT_PAGES, ?callable $progress = null, string $trigger = self::TRIGGER_CP): ?array
    {
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire(self::LOCK)) {
            return null;
        }

        try {
            $started = new DateTime();
            [$plan, $skipped] = $this->plan($siteId, max(1, $maxPages));
            $fetcher = new SafeFetcher($this->transport ??= new HttpTransport(), $this->origins());

            $sites = [];
            $total = count($plan);
            foreach ($plan as $i => $target) {
                if ($progress !== null) {
                    $progress($i, $total, $target['url']);
                }
                $sites[$target['siteId']][] = $this->check($fetcher, $target);
            }
            foreach ($sites as $id => $targets) {
                $sites[$id] = $this->checkLinks($fetcher, $targets, $progress);
                $site = Craft::$app->getSites()->getSiteById($id, true);
                $redirects = $site !== null ? $this->checkRedirects($site, $fetcher) : null;
                if ($redirects !== null) {
                    $sites[$id][] = $redirects;
                }
            }
            // About all sites, and it matters most: once, before everything else.
            $first = array_key_first($sites);
            if ($first !== null) {
                array_unshift($sites[$first], self::checkSearchAccess($first));
            }

            $report = $this->report($sites, $skipped, $started);
            $this->store($report, $trigger);

            return $report;
        } finally {
            $mutex->release(self::LOCK);
        }
    }

    /** Queues a run, unless one is already queued or running. */
    public function start(?int $siteId = null): bool
    {
        if ($this->isRunning()) {
            return false;
        }
        $jobId = Queue::push(new RunDoctor(['siteId' => $siteId]));
        Craft::$app->getCache()->set(self::JOB_CACHE_KEY, $jobId, 3600);

        return true;
    }

    /** Whether a run started from the control panel is waiting or running. */
    public function isRunning(): bool
    {
        $jobId = Craft::$app->getCache()->get(self::JOB_CACHE_KEY);
        if (!is_string($jobId) && !is_int($jobId)) {
            return false;
        }

        return in_array(Craft::$app->getQueue()->status((string)$jobId), [YiiQueue::STATUS_WAITING, YiiQueue::STATUS_RESERVED], true);
    }

    /**
     * The latest report, with when and how it ran.
     *
     * @return array<string, mixed>|null
     */
    public function latest(): ?array
    {
        $row = (new Query())
            ->select(['report', 'startedFrom', 'dateCreated'])
            ->from(Table::DOCTOR_RUNS)
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->one();
        if (!$row) {
            return null;
        }
        $report = Json::decodeIfJson((string)$row['report']);

        return is_array($report) ? $report + ['startedFrom' => (string)$row['startedFrom']] : null;
    }

    /**
     * The latest report, unless it's about another copy of the site.
     *
     * @return array<string, mixed>|null
     */
    public function current(): ?array
    {
        $report = $this->latest();

        return $report !== null && self::isAboutThisCopy($report) ? $report : null;
    }

    /**
     * The latest report's counts and date, cached: read on every control
     * panel page for the nav badge and the daily run. Null when there's
     * none about this copy of the site.
     *
     * @return array{ok: int, problem: int, broken: int, dateFinished: string, environment: string|null, sites: list<array{siteId: int, baseUrl: string}>}|null
     */
    public function summary(): ?array
    {
        $cache = Craft::$app->getCache();
        /** @var array{ok: int, problem: int, broken: int, dateFinished: string, environment: string|null, sites: list<array{siteId: int, baseUrl: string}>}|array{}|false $summary */
        $summary = $cache->get(self::SUMMARY_CACHE_KEY);
        if (!is_array($summary)) {
            $summary = self::summarize($this->latest()) ?? [];
            $cache->set(self::SUMMARY_CACHE_KEY, $summary, 0);
        }

        return $summary !== [] && self::isAboutThisCopy($summary) ? $summary : null;
    }

    /**
     * Whether a report is about this copy of the site. A database copied
     * from another server (production to a laptop, staging to production)
     * brings that server's report along, which says nothing about this one:
     * it was made in another environment, or its sites had other hosts.
     *
     * @param array<string, mixed> $report a report, or its summary
     */
    public static function isAboutThisCopy(array $report): bool
    {
        // Reports made before 1.2.0 don't say in which environment.
        if (is_string($report['environment'] ?? null) && $report['environment'] !== SiteContexts::environment()) {
            return false;
        }
        $host = static fn(mixed $url): string => strtolower((string)parse_url((string)$url, PHP_URL_HOST));
        foreach (is_array($report['sites'] ?? null) ? $report['sites'] : [] as $checked) {
            $site = Craft::$app->getSites()->getSiteById((int)($checked['siteId'] ?? 0), true);
            if ($site !== null && $host($site->getBaseUrl()) !== $host($checked['baseUrl'] ?? '')) {
                return false;
            }
        }

        return true;
    }

    /** URLs the latest report found broken: the nav badge. */
    public function brokenCount(): int
    {
        return $this->summary()['broken'] ?? 0;
    }

    /** Whether the latest report is missing or more than a day old. */
    public function isDue(?DateTime $now = null): bool
    {
        $finished = $this->summary()['dateFinished'] ?? null;
        $finishedAt = $finished !== null ? DateTime::createFromFormat(DATE_ATOM, $finished) : false;

        return $finishedAt === false || ($now ?? new DateTime())->getTimestamp() - $finishedAt->getTimestamp() >= self::DAILY_SECONDS;
    }

    /**
     * The daily run: queues one when the latest report is more than a day
     * old. Called at the end of control panel requests. Tries at most once
     * an hour, so a run that fails (or a queue that isn't running) isn't
     * queued again on every page.
     */
    public function startIfDue(?DateTime $now = null): bool
    {
        $plugin = Plugin::getInstance();
        if (!$plugin->getSettings()->doctorDaily || !$plugin->hasFeature(Feature::Doctor) || !$this->isDue($now)) {
            return false;
        }

        $cache = Craft::$app->getCache();
        $mutex = Craft::$app->getMutex();
        if ($cache->get(self::AUTO_STARTED_CACHE_KEY) !== false || !$mutex->acquire(self::AUTO_STARTED_CACHE_KEY)) {
            return false;
        }
        try {
            $cache->set(self::AUTO_STARTED_CACHE_KEY, true, 3600);

            return $this->start();
        } finally {
            $mutex->release(self::AUTO_STARTED_CACHE_KEY);
        }
    }

    /** For tests: let the daily run try again without waiting an hour. */
    public function forgetAutoStart(): void
    {
        Craft::$app->getCache()->delete(self::AUTO_STARTED_CACHE_KEY);
    }

    /**
     * @param array<string, mixed>|null $report
     * @return array{ok: int, problem: int, broken: int, dateFinished: string, environment: string|null, sites: list<array{siteId: int, baseUrl: string}>}|null
     */
    private static function summarize(?array $report): ?array
    {
        if ($report === null) {
            return null;
        }
        $counts = is_array($report['counts'] ?? null) ? $report['counts'] : [];

        return [
            'ok' => (int)($counts['ok'] ?? 0),
            'problem' => (int)($counts['problem'] ?? 0),
            'broken' => (int)($counts['broken'] ?? 0),
            'dateFinished' => (string)($report['dateFinished'] ?? ''),
            'environment' => is_string($report['environment'] ?? null) ? $report['environment'] : null,
            'sites' => array_values(array_map(static fn(array $site): array => [
                'siteId' => (int)($site['siteId'] ?? 0),
                'baseUrl' => (string)($site['baseUrl'] ?? ''),
            ], is_array($report['sites'] ?? null) ? $report['sites'] : [])),
        ];
    }

    /**
     * Whether the site's own settings keep search engines away, as a row
     * of the report. Nothing is requested for it.
     *
     * @return array<string, mixed>
     */
    private static function checkSearchAccess(int $siteId): array
    {
        $finding = SearchAccess::check();
        $findings = $finding !== null ? [$finding] : [];

        return [
            'kind' => self::KIND_SEARCH,
            'label' => Craft::t('livehand-seo', 'Search engines'),
            'url' => (string)Craft::$app->getSites()->getSiteById($siteId, true)?->getBaseUrl(),
            'elementId' => null,
            'status' => null,
            'seconds' => null,
            'verdict' => Verdict::of($findings)->value,
            'findings' => array_map(static fn(Finding $f): array => $f->toArray(), $findings),
        ];
    }

    /**
     * What to fetch, in report order: per site its pages, then per host
     * robots.txt and HTTPS, then the site's sitemap and llms.txt.
     *
     * @return array{0: list<array{siteId: int, kind: string, label: string, url: string, elementId?: int, pageId?: int|null, expected?: string|null, file?: bool, hasOwnTags?: bool}>, 1: list<string>}
     */
    private function plan(?int $siteId, int $maxPages): array
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $documents = $plugin->getDocuments();
        $crawl = $plugin->getCrawl();
        $hostSiteIds = [];
        foreach ($crawl->hostSites() as $hostSite) {
            $hostSiteIds[(int)$hostSite->id] = true;
        }

        $plan = [];
        $skipped = [];
        foreach ($this->sites($siteId) as $site) {
            $baseUrl = (string)$site->getBaseUrl();
            if (SafeFetcher::origin($baseUrl) === null) {
                $skipped[] = $site->getName();
                continue;
            }
            $id = (int)$site->id;

            // A home page with no entry behind it is a template of its own,
            // which may set its own title and description on purpose.
            $hasPlainHome = self::hasPlainHome($site);
            if ($hasPlainHome) {
                $plan[] = [
                    'siteId' => $id,
                    'kind' => self::KIND_PAGE,
                    'label' => Craft::t('livehand-seo', 'Homepage'),
                    'url' => UrlHelper::siteUrl('', null, null, $id),
                    'expected' => $documents->getRenderer()->render($documents->pageDocument($site, '')),
                    'hasOwnTags' => true,
                ];
            }

            // Pages without an entry that people added have a third of the
            // sample, and what the others leave of it.
            $listed = $this->listedPages($site);
            $room = $maxPages - (int)$hasPlainHome;
            $sample = $this->samplePages($site, $room - min(count($listed), intdiv($maxPages, 3)));
            foreach ($sample as $element) {
                $url = $element->getUrl();
                $head = $documents->headHtml($element);
                if ($url === null || $head === null) {
                    continue;
                }
                $plan[] = ['siteId' => $id, 'kind' => self::KIND_PAGE, 'label' => self::pageLabel($element), 'url' => $url, 'elementId' => (int)$element->id, 'expected' => $head];
            }
            foreach (array_slice($listed, 0, max(0, $room - count($sample))) as $page) {
                $plan[] = [
                    'siteId' => $id,
                    'kind' => self::KIND_PAGE,
                    'label' => (string)$page->label(),
                    'url' => TemplatePages::url($page),
                    'pageId' => $page->id,
                    'expected' => $documents->getRenderer()->render($documents->pageDocument($site, $page->uri)),
                    // Its title can be its main heading, which can change with every view.
                    'hasOwnTags' => $page->own !== [] || ($page->name === null && $page->overrides->title === null),
                ];
            }

            // robots.txt and HTTPS belong to a host: checked once, with its main site.
            if (isset($hostSiteIds[$id])) {
                $origin = (string)SafeFetcher::origin($baseUrl);
                if ($settings->robotsTxtEnabled) {
                    $plan[] = ['siteId' => $id, 'kind' => self::KIND_ROBOTS, 'label' => 'robots.txt', 'url' => $origin . '/robots.txt', 'expected' => $crawl->robotsTxt($site), 'file' => $crawl->physicalFile() !== null];
                }
                $plan[] = ['siteId' => $id, 'kind' => self::KIND_HTTPS, 'label' => 'HTTPS', 'url' => $origin . '/'];
            }

            if ($settings->sitemapsEnabled) {
                $sitemaps = $plugin->getSitemaps();
                $plan[] = ['siteId' => $id, 'kind' => self::KIND_SITEMAP, 'label' => 'sitemap.xml', 'url' => rtrim($baseUrl, '/') . '/sitemap.xml', 'expected' => $sitemaps->indexXml($site)];
                // The first file of the first group: proves the files are served too.
                $group = $sitemaps->groups($site)[0] ?? null;
                if ($group !== null && isset($group['urls'][0])) {
                    $plan[] = ['siteId' => $id, 'kind' => self::KIND_SITEMAP, 'label' => basename((string)parse_url($group['urls'][0], PHP_URL_PATH)), 'url' => $group['urls'][0], 'expected' => $sitemaps->fileXml($site, $group['name'], 1)];
                }
            }

            if ($settings->llmsTxtEnabled && $plugin->hasFeature(Feature::LlmsTxt)) {
                $llms = $plugin->getLlms();
                $plan[] = ['siteId' => $id, 'kind' => self::KIND_LLMS, 'label' => 'llms.txt', 'url' => rtrim($baseUrl, '/') . '/llms.txt', 'expected' => $llms->llmsTxt($site), 'file' => $llms->physicalFile($site) !== null];
            }

            // ads.txt, security.txt and the rest: the ones this site has, where crawlers look for them.
            $siteFiles = $plugin->getSiteFiles();
            if ($siteFiles->available() && $siteFiles->isAtHostRoot($site)) {
                foreach (SiteFile::cases() as $file) {
                    $text = $siteFiles->text($site, $file);
                    if ($text !== null) {
                        $plan[] = ['siteId' => $id, 'kind' => self::KIND_SITE_FILE, 'label' => $file->label(), 'url' => $siteFiles->url($site, $file), 'expected' => $text, 'file' => $siteFiles->physicalFile($file) !== null, 'siteFile' => $file->value];
                    }
                }
            }
        }

        return [$plan, $skipped];
    }

    /**
     * @param array{siteId: int, kind: string, label: string, url: string, elementId?: int, pageId?: int|null, expected?: string|null, file?: bool, siteFile?: string, hasOwnTags?: bool} $target
     * @return array<string, mixed>
     */
    private function check(SafeFetcher $fetcher, array $target): array
    {
        $fetch = null;
        $links = [];
        if ($target['kind'] === self::KIND_HTTPS) {
            // An https:// host should redirect its http:// address there.
            $http = HttpsDiagnosis::httpVersion($target['url']);
            $fetch = $http !== null && $fetcher->allows($http) ? $fetcher->fetch($http) : null;
            $findings = HttpsDiagnosis::run($target['url'], $fetch);
        } elseif (!$fetcher->allows($target['url'])) {
            // A page whose URL isn't on its site's host (a misconfigured base URL).
            $findings = [Finding::of('live.error', ['url' => $target['url'], 'status' => 0, 'reason' => 'off-site'])];
        } else {
            $fetch = $fetcher->fetch($target['url'], $target['kind'] === self::KIND_ROBOTS ? RobotsTxtDiagnosis::MAX_HOPS : SafeFetcher::MAX_HOPS);
            $findings = match ($target['kind']) {
                self::KIND_PAGE => PageDiagnosis::run(
                    $fetch,
                    (string)($target['expected'] ?? ''),
                    $links,
                    // Craft's own noindex is on every page: said once (see checkSearchAccess()).
                    isHiddenByCms: Craft::$app->getConfig()->getGeneral()->disallowRobots,
                    hasOwnTags: $target['hasOwnTags'] ?? false,
                ),
                self::KIND_ROBOTS => RobotsTxtDiagnosis::run($fetch, (string)($target['expected'] ?? ''), $target['file'] ?? false),
                self::KIND_LLMS => LlmsTxtDiagnosis::run($fetch, (string)($target['expected'] ?? ''), $target['file'] ?? false),
                self::KIND_SITE_FILE => SiteFileDiagnosis::run($fetch, SiteFile::from((string)($target['siteFile'] ?? '')), (string)($target['expected'] ?? ''), new DateTimeImmutable(), $target['file'] ?? false),
                default => SitemapDiagnosis::run($fetch, $target['expected'] ?? null),
            };
        }

        return [
            'kind' => $target['kind'],
            'label' => $target['label'],
            'url' => $target['url'],
            'elementId' => $target['elementId'] ?? null,
            // A page without an entry (see TemplatePages).
            'pageId' => $target['pageId'] ?? null,
            'status' => $fetch?->final()->status,
            'seconds' => self::seconds($fetch),
            'verdict' => Verdict::of($findings)->value,
            'findings' => array_map(static fn(Finding $f): array => $f->toArray(), $findings),
            // For checkLinks(), which removes them.
            '_findings' => $findings,
            '_links' => $target['kind'] === self::KIND_PAGE ? ($links ?? []) : [],
            '_broken' => $fetch !== null && $target['kind'] === self::KIND_PAGE ? LinkDiagnosis::brokenStatus($fetch) : null,
        ];
    }

    /**
     * Checks the links a site's checked pages make to the site (the most
     * linked first, at most LinkDiagnosis::MAX_LINKS_PER_SITE), and adds a
     * broken-link finding to each page that links to one that's broken.
     * Pages fetched this run aren't fetched again.
     *
     * @param list<array<string, mixed>> $targets the site's checked targets
     * @return list<array<string, mixed>>
     */
    private function checkLinks(SafeFetcher $fetcher, array $targets, ?callable $progress): array
    {
        $linksByPage = [];
        $known = [];
        foreach ($targets as $i => $target) {
            if ($target['kind'] === self::KIND_PAGE) {
                $linksByPage[$i] = $target['_links'];
                $known[$target['url']] = $target['_broken'];
            }
        }
        $broken = array_filter($known, static fn(?int $status): bool => $status !== null);
        $toFetch = LinkDiagnosis::plan($linksByPage, array_fill_keys(array_keys($known), true));
        foreach ($toFetch as $n => $link) {
            if (!$fetcher->allows($link)) {
                continue;
            }
            if ($progress !== null) {
                $progress($n, count($toFetch), $link);
            }
            $status = LinkDiagnosis::brokenStatus($fetcher->fetch($link));
            if ($status !== null) {
                $broken[$link] = $status;
            }
        }

        foreach ($targets as $i => $target) {
            $finding = $broken !== [] && isset($linksByPage[$i]) ? LinkDiagnosis::forPage($target['url'], $linksByPage[$i], $broken) : null;
            if ($finding !== null) {
                $findings = [...$target['_findings'], $finding];
                $target['findings'][] = $finding->toArray();
                $target['verdict'] = Verdict::of($findings)->value;
            }
            unset($target['_findings'], $target['_links'], $target['_broken']);
            $targets[$i] = $target;
        }

        return $targets;
    }

    /**
     * Follows the site's exact redirects, the most used first (at most
     * RedirectDiagnosis::MAX_PER_SITE), from their old address to wherever
     * they finally lead, other sites included, and reports those that end
     * in an error. Other sites are only requested at public addresses.
     *
     * @return array<string, mixed>|null the report's "Redirects" row, or null with none to follow
     */
    private function checkRedirects(Site $site, SafeFetcher $fetcher): ?array
    {
        $rows = (new Query())
            ->select(['id', 'source', 'destination', 'statusCode', 'elementId'])
            ->from(Table::REDIRECTS)
            ->where(['enabled' => true, 'matchType' => MatchType::Exact->value])
            ->andWhere(['or', ['siteId' => null], ['siteId' => $site->id]])
            ->andWhere(['not', ['statusCode' => 410]])
            ->orderBy(['hitCount' => SORT_DESC, 'id' => SORT_ASC])
            ->limit(RedirectDiagnosis::MAX_PER_SITE)
            ->all();
        if ($rows === []) {
            return null;
        }

        $follower = new RedirectFollower($fetcher, $this->elsewhere ??= new PublicTransport());
        $base = rtrim((string)$site->getBaseUrl(), '/');
        $findings = [];
        foreach ($rows as $row) {
            $source = (string)$row['source'];
            $url = $base . '/' . implode('/', array_map('rawurlencode', explode('/', $source)));
            if (!$fetcher->allows($url)) {
                continue;
            }
            $finding = RedirectDiagnosis::run($url, '/' . $source, $follower->follow($url));
            if ($finding !== null) {
                $findings[] = Finding::of($finding->id, $finding->data + [
                    'redirectId' => (int)$row['id'],
                    // What it was when followed: the Redirects screen shows the result only while it still is.
                    'checked' => RedirectChecks::liveSignature($row),
                ]);
            }
        }

        return [
            'kind' => self::KIND_REDIRECTS,
            'label' => Craft::t('livehand-seo', '{count, plural, =1{1 redirect} other{# redirects}} followed', ['count' => count($rows)]),
            'url' => $base . '/',
            'elementId' => null,
            'status' => null,
            'seconds' => null,
            'verdict' => Verdict::of($findings)->value,
            'findings' => array_map(static fn(Finding $f): array => $f->toArray(), $findings),
        ];
    }

    /**
     * @param array<int, list<array<string, mixed>>> $targetsBySite
     * @param list<string> $skipped names of sites without an absolute base URL
     * @return array{dateStarted: string, dateFinished: string, environment: string, counts: array<string, int>, skipped: list<string>, sites: list<array{siteId: int, name: string, baseUrl: string, targets: list<array<string, mixed>>}>}
     */
    private function report(array $targetsBySite, array $skipped, DateTime $started): array
    {
        $counts = [Verdict::Ok->value => 0, Verdict::Problem->value => 0, Verdict::Broken->value => 0];
        $sites = [];
        foreach ($targetsBySite as $siteId => $targets) {
            $site = Craft::$app->getSites()->getSiteById($siteId, true);
            foreach ($targets as $target) {
                $counts[$target['verdict']]++;
            }
            $sites[] = [
                'siteId' => $siteId,
                'name' => $site?->getName() ?? (string)$siteId,
                'baseUrl' => (string)$site?->getBaseUrl(),
                'targets' => $targets,
            ];
        }

        return [
            'dateStarted' => $started->format(DATE_ATOM),
            'dateFinished' => (new DateTime())->format(DATE_ATOM),
            'environment' => SiteContexts::environment(),
            'counts' => $counts,
            'skipped' => $skipped,
            'sites' => $sites,
        ];
    }

    /** @param array<string, mixed> $report */
    private function store(array $report, string $trigger): void
    {
        $db = Craft::$app->getDb();
        Db::insert(Table::DOCTOR_RUNS, ['startedFrom' => $trigger, 'report' => Json::encode($report)]);

        $keep = (new Query())->select(['id'])->from(Table::DOCTOR_RUNS)
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])->limit(self::KEEP_RUNS)->column($db);
        Db::delete(Table::DOCTOR_RUNS, ['not', ['id' => $keep]]);
        Craft::$app->getCache()->set(self::SUMMARY_CACHE_KEY, self::summarize($report) ?? [], 0);
    }

    /**
     * Enabled sites with URLs, or the one asked for.
     *
     * @return list<Site>
     */
    private function sites(?int $siteId): array
    {
        return array_values(array_filter(
            Craft::$app->getSites()->getAllSites(false),
            static fn(Site $site): bool => $site->enabled && $site->hasUrls && ($siteId === null || (int)$site->id === $siteId),
        ));
    }

    /**
     * Every scheme, host and port the sites answer on, in http and https,
     * so redirects between the two can be followed.
     *
     * @return list<string>
     */
    private function origins(): array
    {
        $origins = [];
        foreach (Craft::$app->getSites()->getAllSites(true) as $site) {
            $origin = $site->hasUrls ? SafeFetcher::origin((string)$site->getBaseUrl()) : null;
            if ($origin !== null) {
                $hostAndPort = substr($origin, strpos($origin, '://') + 3);
                $origins[] = 'http://' . $hostAndPort;
                $origins[] = 'https://' . $hostAndPort;
            }
        }

        return array_values(array_unique($origins));
    }

    /**
     * Whether the site's home page is a template with no entry (or other
     * element) behind it. Not on a headless site: another app serves that.
     */
    private static function hasPlainHome(Site $site): bool
    {
        return !Craft::$app->getConfig()->getGeneral()->headlessMode
            && Craft::$app->getElements()->getElementByUri(Element::HOMEPAGE_URI, (int)$site->id, true) === null;
    }

    /**
     * The pages without an entry that people added (see TemplatePages), the
     * ones at the top of the site first. Not on a headless site: another app
     * serves those.
     *
     * @return list<TemplatePage>
     */
    private function listedPages(Site $site): array
    {
        if (Craft::$app->getConfig()->getGeneral()->headlessMode) {
            return [];
        }
        $pages = array_filter(
            Plugin::getInstance()->getTemplatePages()->findable((int)$site->id),
            static fn(TemplatePage $page): bool => !$page->isHome(),
        );
        usort($pages, static fn(TemplatePage $a, TemplatePage $b): int => [substr_count($a->uri, '/'), $a->uri] <=> [substr_count($b->uri, '/'), $b->uri]);

        return $pages;
    }

    /**
     * The homepage, then the most recently updated live page of each
     * section, category group, product type and other element type with SEO data.
     *
     * @return list<Element>
     */
    private function samplePages(Site $site, int $max): array
    {
        if ($max < 1) {
            return [];
        }
        $pages = [];
        $add = static function(?ElementInterface $element) use (&$pages): void {
            if ($element instanceof Element && !isset($pages[$element->id])) {
                $pages[$element->id] = $element;
            }
        };

        $add(Entry::find()->siteId($site->id)->uri(Element::HOMEPAGE_URI)->one());

        $sections = Craft::$app->getEntries()->getAllSections();
        usort($sections, static fn($a, $b): int => strcmp((string)$a->name, (string)$b->name));
        foreach ($sections as $section) {
            if (count($pages) >= $max) {
                break;
            }
            $settings = $section->getSiteSettings()[$site->id] ?? null;
            if ($settings !== null && $settings->hasUrls) {
                $add(Entry::find()->sectionId($section->id)->siteId($site->id)->uri(ElementUrls::PAGES)
                    ->andWhere(['not', ['elements_sites.uri' => Element::HOMEPAGE_URI]])
                    ->orderBy(['elements.dateUpdated' => SORT_DESC])->one());
            }
        }

        foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
            if (count($pages) >= $max) {
                break;
            }
            $settings = $group->getSiteSettings()[$site->id] ?? null;
            if ($settings !== null && $settings->hasUrls) {
                $add(Category::find()->groupId($group->id)->siteId($site->id)->uri(ElementUrls::PAGES)
                    ->orderBy(['elements.dateUpdated' => SORT_DESC])->one());
            }
        }

        foreach (PageSources::active() as $source) {
            foreach ($source->groups() as $group) {
                if (count($pages) >= $max) {
                    break 2;
                }
                if ($source->hasUrls($group, (int)$site->id)) {
                    $query = $source->elementType()::find()->siteId($site->id)->uri(ElementUrls::PAGES)
                        ->orderBy(['elements.dateUpdated' => SORT_DESC]);
                    $source->restrictQuery($query, $group->id);
                    $add($query->one());
                }
            }
        }

        // Other page types with SEO data.
        $types = (new Query())
            ->select(['elements.type'])->distinct()
            ->from(['documents' => Table::DOCUMENTS])
            ->innerJoin(['elements' => \craft\db\Table::ELEMENTS], '[[elements.id]] = [[documents.elementId]]')
            ->where(['documents.siteId' => $site->id])
            ->andWhere(['not', ['elements.type' => [Entry::class, Category::class, ...PageSources::elementTypes()]]])
            ->column();
        foreach ($types as $type) {
            if (count($pages) >= $max) {
                break;
            }
            if (is_string($type) && is_subclass_of($type, ElementInterface::class) && $type::hasUris()) {
                $add($type::find()->siteId($site->id)->uri(ElementUrls::PAGES)->orderBy(['elements.dateUpdated' => SORT_DESC])->one());
            }
        }

        $documents = Plugin::getInstance()->getDocuments();

        return array_slice(array_values(array_filter(
            $pages,
            static fn(Element $element): bool => $documents->shouldHaveDocument($element),
        )), 0, $max);
    }

    private static function pageLabel(Element $element): string
    {
        if ($element->uri === Element::HOMEPAGE_URI) {
            return Craft::t('livehand-seo', 'Homepage');
        }

        return trim((string)$element->title) ?: (string)$element->uri;
    }

    private static function seconds(?FetchResult $fetch): ?float
    {
        $seconds = $fetch?->final()->seconds;

        return $seconds !== null ? round($seconds, 2) : null;
    }
}
