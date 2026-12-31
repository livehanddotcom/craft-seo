<?php

declare(strict_types=1);

namespace LiveHand\Seo\Background;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use DateTime;
use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LiveHand\Seo\Cp\Crawl;
use LiveHand\Seo\Cp\SearchAccess;
use LiveHand\Seo\Cp\SiteFiles;
use LiveHand\Seo\Cp\Text;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Publishing\Documents;
use LiveHand\Seo\Publishing\Files;
use LiveHand\Seo\Publishing\Later;
use LiveHand\Seo\Publishing\Llms;
use LiveHand\Seo\Publishing\Lookups;
use LiveHand\Seo\Publishing\Output;
use LiveHand\Seo\Publishing\PageList;
use LiveHand\Seo\Publishing\TemplatePage;
use LiveHand\Seo\Publishing\TemplatePages;
use LiveHand\Seo\Publishing\Views;
use LiveHand\Seo\Redirects\RedirectChecks;
use LiveHand\Seo\Engine\Render\HtmlHeadRenderer;
use LiveHand\Seo\Engine\Checks\Finding;
use LiveHand\Seo\Engine\Doctor\FetchResult;
use LiveHand\Seo\Engine\Doctor\HttpsDiagnosis;
use LiveHand\Seo\Engine\Doctor\LinkDiagnosis;
use LiveHand\Seo\Engine\Doctor\PageDiagnosis;
use LiveHand\Seo\Engine\Doctor\RedirectDiagnosis;
use LiveHand\Seo\Engine\Doctor\RedirectFollower;
use LiveHand\Seo\Engine\Redirect\MatchType;
use LiveHand\Seo\Engine\Doctor\LlmsTxtDiagnosis;
use LiveHand\Seo\Engine\Doctor\RobotsTxtDiagnosis;
use LiveHand\Seo\Engine\Doctor\SafeFetcher;
use LiveHand\Seo\Engine\Doctor\SiteFileDiagnosis;
use LiveHand\Seo\Engine\Doctor\SitemapDiagnosis;
use LiveHand\Seo\Engine\Doctor\Transport;
use LiveHand\Seo\Engine\Doctor\Verdict;
use LiveHand\Seo\Engine\SiteFiles\SiteFile;
use LiveHand\Seo\Plugin;

/**
 * The Doctor: fetches the live site over HTTP, as a crawler would, and
 * checks that what it serves is what the plugin outputs.
 *
 * First, from the settings alone, whether search engines may look at the
 * site at all (see SearchAccess). Then per site a sample of pages (the
 * homepage, then the most recently updated page of each section, since
 * templates differ by those, and the pages without an entry that people
 * listed), the sitemap and llms.txt. Per host it checks robots.txt and
 * HTTPS. Only the site's own URLs are requested (see SafeFetcher). Each
 * run's report is stored; the last few are kept.
 */
final class Doctor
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
    public const JOB_CACHE_KEY = 'livehand-seo:doctor:job';
    private const LOCK = 'livehand-seo:doctor';
    private const SUMMARY_CACHE_KEY = 'livehand-seo:doctor:latest';
    private const AUTO_STARTED_CACHE_KEY = 'livehand-seo:doctor:auto-started';
    /** How old the latest report may be before the daily run starts another. */
    private const DAILY_SECONDS = 86400;

    private ?Transport $transport = null;
    private ?Transport $elsewhere = null;

    /** For tests: answer requests without the network. */
    public function setTransport(?Transport $transport): void
    {
        $this->transport = $transport;
    }

    /** For tests: the client for other sites a redirect leads to (see PublicTransport). */
    public function setElsewhereTransport(?Transport $transport): void
    {
        $this->elsewhere = $transport;
    }

    /**
     * Checks the live site and stores the report.
     *
     * @param int|null $siteId one site, or null for every site
     * @param callable(int, int, string): void|null $progress called before each URL with (done, total, label)
     * @return array<string, mixed>|null the report (see report()), or null when another run holds the lock
     */
    public function run(?int $siteId = null, int $maxPages = self::DEFAULT_PAGES, ?callable $progress = null, string $trigger = self::TRIGGER_CP, ?RunDoctor $worker = null): ?array
    {
        $mutex = Cache::lock(self::LOCK, 1860, $worker?->token);
        if (!Feature::Doctor->enabled() || !$mutex->get()) {
            // A different run (for example, the console command) may have
            // acquired the lock since dispatch. Only clear our own ticket.
            if ($worker && $mutex instanceof \Illuminate\Cache\Lock && !$mutex->isOwnedByCurrentProcess()) {
                $this->finished($worker->token);
            }
            return null;
        }

        try {
            $worker?->heartbeat();
            $started = new DateTime();
            [$plan, $skipped] = $this->plan($siteId, max(1, $maxPages));
            $fetcher = new SafeFetcher(self::watched($this->transport ??= new HttpTransport(), $worker), $this->origins());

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
                $site = app(Sites::class)->getSiteById($id, true);
                $redirects = $site !== null ? $this->checkRedirects($site, $fetcher, $worker) : null;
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
            $mutex->release();
            if ($worker) {
                $this->finished($worker->token);
            }
        }
    }

    /** Renew even during a long chain of links or redirects. */
    private static function watched(Transport $transport, ?RunDoctor $worker): Transport
    {
        if (!$worker) {
            return $transport;
        }
        return new class ($transport, $worker) implements Transport {
            public function __construct(private Transport $transport, private RunDoctor $worker) {}

            public function get(string $url): \LiveHand\Seo\Engine\Doctor\HttpResponse
            {
                $this->worker->heartbeat();
                return $this->transport->get($url);
            }
        };
    }

    /** Queues a run, unless one is already queued or running. */
    public function start(?int $siteId = null): bool
    {
        $token = (string)Str::uuid();
        if (!Feature::Doctor->enabled() || $this->isRunning() || !Cache::add(self::JOB_CACHE_KEY, $token, 3600)) {
            return false;
        }
        try {
            Later::dispatch('livehand-seo:doctor', new RunDoctor($siteId, $token));
        } catch (\Throwable $error) {
            $this->finished($token);
            throw $error;
        }

        return true;
    }

    public function queueWarning(): bool
    {
        $queue = \CraftCms\Cms\Cms::config()->queue;
        return $queue->runAutomatically && !$queue->tracks($queue->lowPriorityName);
    }

    public function schedulerWarning(): bool
    {
        return !app(\CraftCms\Cms\Console\SchedulerHeartbeat::class)->isRunning();
    }

    public function isRunning(bool $cleanUp = true): bool
    {
        $token = Cache::get(self::JOB_CACHE_KEY);
        if (!$token) {
            return false;
        }
        if (Cache::has(self::LOCK.':started:'.$token) && !Cache::has(self::LOCK.':alive:'.$token)) {
            if ($cleanUp) {
                $this->finished($token);
            }
            return false;
        }
        return true;
    }

    public function workerAlive(string $token): bool
    {
        return Cache::has(self::LOCK.':alive:'.$token);
    }

    public function ownsRun(string $token): bool
    {
        return Cache::get(self::JOB_CACHE_KEY) === $token;
    }

    public function pulse(string $token): void
    {
        Cache::put(self::LOCK.':alive:'.$token, true, 150);
        Cache::add(self::LOCK.':started:'.$token, true, 3600);
    }

    public function finished(string $token): void
    {
        Cache::restoreLock(self::LOCK, $token)->release();
        Cache::forget(self::LOCK.':started:'.$token);
        Cache::forget(self::LOCK.':alive:'.$token);
        if (Cache::get(self::JOB_CACHE_KEY) === $token) {
            Cache::forget(self::JOB_CACHE_KEY);
        }
    }

    /**
     * The latest report, with when and how it ran.
     *
     * @return array<string, mixed>|null
     */
    public function latest(): ?array
    {
        $row = DB::table('livehandseo_doctor_runs')->orderByDesc('dateCreated')->orderByDesc('id')->first();
        $report = $row ? json_decode($row->report, true) : null;

        return is_array($report) ? $report + ['startedFrom' => $row->startedFrom] : null;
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
     * @return array{ok: int, problem: int, broken: int, dateFinished: string, environment: ?string, sites: list<array{siteId: int, baseUrl: string}>}|null
     */
    public function summary(): ?array
    {
        $summary = Cache::rememberForever(self::SUMMARY_CACHE_KEY, fn () => self::summarize($this->latest()) ?? []);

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
        // Reports made before 2.0.0-beta.3 don't say in which environment.
        if (is_string($report['environment'] ?? null) && $report['environment'] !== (string)app()->environment()) {
            return false;
        }
        $host = static fn (mixed $url): string => strtolower((string)parse_url((string)$url, PHP_URL_HOST));
        foreach (is_array($report['sites'] ?? null) ? $report['sites'] : [] as $checked) {
            $site = app(Sites::class)->getSiteById((int)($checked['siteId'] ?? 0), true);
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
        if (!Plugin::settings()->doctorDaily || !$plugin->hasFeature(Feature::Doctor) || !$this->isDue($now)) {
            return false;
        }

        return Cache::add(self::AUTO_STARTED_CACHE_KEY, true, 3600) && $this->start();
    }

    public function forgetAutoStart(): void
    {
        Cache::forget(self::AUTO_STARTED_CACHE_KEY);
    }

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
            'sites' => array_values(array_map(static fn (array $site): array => [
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
            'label' => Text::t('Search engines'),
            'url' => (string)app(Sites::class)->getSiteById($siteId, true)?->getBaseUrl(),
            'elementId' => null,
            'status' => null,
            'seconds' => null,
            'verdict' => Verdict::of($findings)->value,
            'findings' => array_map(static fn (Finding $f): array => $f->toArray(), $findings),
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
        $crawl = app(Crawl::class);
        $files = app(Files::class);
        $siteFiles = app(SiteFiles::class);
        $hostSiteIds = [];
        foreach ($crawl->hostSites() as $hostSite) {
            $hostSiteIds[(int)$hostSite->id] = true;
        }

        $plan = [];
        $skipped = [];
        foreach ($this->sites($siteId) as $site) {
            $baseUrl = (string)$site->getBaseUrl();
            if (SafeFetcher::origin($baseUrl) === null) {
                $skipped[] = $site->name;
                continue;
            }
            $id = (int)$site->id;

            // A home page with no entry behind it is a template of its own,
            // which may set its own title and description on purpose.
            $hasPlainHome = self::hasPlainHome($site);
            if ($hasPlainHome) {
                $plan[] = ['siteId' => $id, 'kind' => self::KIND_PAGE, 'label' => Text::t('Homepage'), 'url' => Documents::templateUrl($site, ''),
                    'expected' => (new HtmlHeadRenderer())->render(Output::forEnvironment(TemplatePages::document($site, ''))), 'hasOwnTags' => true];
            }

            // Pages without an entry that people listed have a third of the sample, and what the others leave of it.
            $listed = self::listedPages($site);
            $room = $maxPages - (int)$hasPlainHome;
            $sample = $this->samplePages($site, $room - min(count($listed), intdiv($maxPages, 3)));
            foreach ($sample as $element) {
                // With the noindex that the plugin itself adds outside production.
                $document = Output::forEnvironment(Views::document($element));
                $plan[] = ['siteId' => $id, 'kind' => self::KIND_PAGE, 'label' => self::pageLabel($element), 'url' => (string)$element->getUrl(),
                    'elementId' => (int)$element->id, 'expected' => (new HtmlHeadRenderer())->render($document)];
            }
            foreach (array_slice($listed, 0, max(0, $room - count($sample))) as $page) {
                $plan[] = ['siteId' => $id, 'kind' => self::KIND_PAGE, 'label' => (string)$page->label(), 'url' => TemplatePages::url($site, $page->uri), 'pageId' => $page->id,
                    'expected' => (new HtmlHeadRenderer())->render(Output::forEnvironment(TemplatePages::document($site, $page->uri))),
                    // Its title can be its main heading, which can change with every view.
                    'hasOwnTags' => $page->own !== [] || ($page->name === null && $page->overrides->title === null)];
            }

            // robots.txt and HTTPS belong to a host: checked once, with its main site.
            if (isset($hostSiteIds[$id])) {
                $origin = (string)SafeFetcher::origin($baseUrl);
                $robots = $files->robotsTxt($site);
                if ($robots) {
                    $plan[] = ['siteId' => $id, 'kind' => self::KIND_ROBOTS, 'label' => 'robots.txt', 'url' => $origin . '/robots.txt', 'expected' => $robots, 'file' => $crawl->physicalFile() !== null];
                }
                $plan[] = ['siteId' => $id, 'kind' => self::KIND_HTTPS, 'label' => 'HTTPS', 'url' => $origin . '/'];
            }

            $index = $files->read($site, 'sitemap.xml');
            if ($index) {
                $plan[] = ['siteId' => $id, 'kind' => self::KIND_SITEMAP, 'label' => 'sitemap.xml', 'url' => rtrim($baseUrl, '/') . '/sitemap.xml', 'expected' => $index];
                // The first file of the first group: proves the files are served too.
                $group = $files->groups($site)[0] ?? null;
                if ($group !== null) {
                    $name = "$group[name]-1.xml";
                    $plan[] = ['siteId' => $id, 'kind' => self::KIND_SITEMAP, 'label' => $name, 'url' => $group['urls'][0], 'expected' => $files->read($site, "sitemaps/$name") ?: null];
                }
            }

            $llms = $files->read($site, 'llms.txt');
            if ($llms) {
                $plan[] = ['siteId' => $id, 'kind' => self::KIND_LLMS, 'label' => 'llms.txt', 'url' => rtrim($baseUrl, '/') . '/llms.txt', 'expected' => $llms, 'file' => app(Llms::class)->physicalFile($site) !== null];
            }

            // ads.txt, security.txt and the rest: the ones this site has, where crawlers look for them.
            foreach (SiteFile::cases() as $file) {
                $text = $files->read($site, $file->path());
                if ($text) {
                    $plan[] = ['siteId' => $id, 'kind' => self::KIND_SITE_FILE, 'label' => $file->label(), 'url' => $siteFiles->url($site, $file), 'expected' => $text, 'file' => $siteFiles->physicalFile($file) !== null, 'siteFile' => $file->value];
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
                    isHiddenByCms: Cms::config()->disallowRobots,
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
            // A page without an entry (see PageList).
            'pageId' => $target['pageId'] ?? null,
            'status' => $fetch?->final()->status,
            'seconds' => self::seconds($fetch),
            'verdict' => Verdict::of($findings)->value,
            'findings' => array_map(static fn (Finding $f): array => $f->toArray(), $findings),
            // For checkLinks(), which removes them.
            '_findings' => $findings,
            '_links' => $target['kind'] === self::KIND_PAGE ? $links : [],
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
                $linksByPage[$target['url']] = $target['_links'];
                $known[$target['url']] = $target['_broken'];
            }
        }
        $broken = array_filter($known, static fn (?int $status): bool => $status !== null);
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
            $finding = $broken !== [] && isset($linksByPage[$target['url']]) ? LinkDiagnosis::forPage($target['url'], $linksByPage[$target['url']], $broken) : null;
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
    private function checkRedirects(Site $site, SafeFetcher $fetcher, ?RunDoctor $worker = null): ?array
    {
        $rows = DB::table('livehandseo_redirects')
            ->where(['enabled' => true, 'matchType' => MatchType::Exact->value])
            ->where(fn ($q) => $q->whereNull('siteId')->orWhere('siteId', $site->id))
            ->where('statusCode', '<>', 410)->orderByDesc('hitCount')->orderBy('id')
            ->limit(RedirectDiagnosis::MAX_PER_SITE)->get()->map(fn ($row) => (array)$row)->all();
        if ($rows === []) {
            return null;
        }

        $follower = new RedirectFollower($fetcher, self::watched($this->elsewhere ??= new PublicTransport(), $worker));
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
            'label' => Text::t('{count, plural, =1{1 redirect} other{# redirects}} followed', ['count' => count($rows)]),
            'url' => $base . '/',
            'elementId' => null,
            'status' => null,
            'seconds' => null,
            'verdict' => Verdict::of($findings)->value,
            'findings' => array_map(static fn (Finding $f): array => $f->toArray(), $findings),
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
            $site = app(Sites::class)->getSiteById($siteId, true);
            if ($site === null) {
                continue; // deleted since the check started
            }
            foreach ($targets as $target) {
                $counts[$target['verdict']]++;
            }
            $sites[] = [
                'siteId' => $siteId,
                'name' => $site->name,
                'baseUrl' => (string)$site->getBaseUrl(),
                'targets' => $targets,
            ];
        }

        return [
            'dateStarted' => $started->format(DATE_ATOM),
            'dateFinished' => (new DateTime())->format(DATE_ATOM),
            'environment' => (string)app()->environment(),
            'counts' => $counts,
            'skipped' => $skipped,
            'sites' => $sites,
        ];
    }

    /** @param array<string, mixed> $report */
    private function store(array $report, string $trigger): void
    {
        $now = now()->utc();
        $table = DB::table('livehandseo_doctor_runs');
        $table->insert(['uid' => (string)Str::uuid(), 'startedFrom' => $trigger, 'report' => json_encode($report, JSON_THROW_ON_ERROR),
            'dateCreated' => $now, 'dateUpdated' => $now]);
        $keep = (clone $table)->orderByDesc('dateCreated')->orderByDesc('id')->limit(self::KEEP_RUNS)->pluck('id');
        $table->whereNotIn('id', $keep)->delete();
        Cache::forever(self::SUMMARY_CACHE_KEY, self::summarize($report) ?? []);
    }

    /**
     * Enabled sites with URLs, or the one asked for.
     *
     * @return list<Site>
     */
    private function sites(?int $siteId): array
    {
        return array_values(array_filter(
            app(Sites::class)->getAllSites(false)->all(),
            static fn (Site $site): bool => $site->enabled && $site->hasUrls && ($siteId === null || (int)$site->id === $siteId),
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
        foreach (app(Sites::class)->getAllSites(true) as $site) {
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
     * Whether the site's home page is a template with no entry behind it.
     * Not on a headless site: another app serves that.
     */
    private static function hasPlainHome(Site $site): bool
    {
        return !Cms::config()->headlessMode && app(Elements::class)->getElementByUri('', $site->id, true) === null;
    }

    /**
     * The pages without an entry that people listed (see PageList), the ones at the top of
     * the site first. Not on a headless site: another app serves those.
     *
     * @return list<TemplatePage>
     */
    private static function listedPages(Site $site): array
    {
        if (Cms::config()->headlessMode) {
            return [];
        }
        $pages = array_filter(PageList::findable((int)$site->id), static fn (TemplatePage $page) => !$page->isHome());
        usort($pages, static fn (TemplatePage $a, TemplatePage $b) => [substr_count($a->uri, '/'), $a->uri] <=> [substr_count($b->uri, '/'), $b->uri]);

        return $pages;
    }

    /**
     * The homepage, then the most recently updated live page of each section.
     *
     * @return list<Entry>
     */
    private function samplePages(Site $site, int $max): array
    {
        if ($max < 1) {
            return [];
        }
        $pages = [];
        $add = static function (?Entry $entry) use (&$pages): void {
            if ($entry?->getUrl()) {
                $pages[$entry->id] = $entry;
            }
        };
        $add(Lookups::entryAt($site->id, ''));
        $sections = app(\CraftCms\Cms\Section\Sections::class)->getAllSections();
        foreach ($sections as $section) {
            if (count($pages) >= $max) {
                break;
            }
            if ($section->getSiteSettings()[$site->id]->hasUrls ?? false) {
                $add(Entry::find()->sectionId($section->id)->siteId($site->id)
                    // With a page of its own, so not one at "faq#shipping".
                    ->where('elements_sites.uri', 'not like', '%#%')->orderByDesc('elements.dateUpdated')->one());
            }
        }
        return array_slice(array_values($pages), 0, $max);
    }

    private static function pageLabel(Entry $element): string
    {
        return $element->uri === '__home__' ? Text::t('Homepage') : (trim((string)$element->title) ?: (string)$element->uri);
    }

    private static function seconds(?FetchResult $fetch): ?float
    {
        $seconds = $fetch?->final()->seconds;

        return $seconds !== null ? round($seconds, 2) : null;
    }
}
