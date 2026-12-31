<?php

declare(strict_types=1);

namespace LiveHand\Seo\Api;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Mcp\Attributes\RequiresPermission;
use CraftCms\Cms\Mcp\McpActor;
use CraftCms\Cms\Section\Sections;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Background\Doctor;
use LiveHand\Seo\Background\IndexNow;
use LiveHand\Seo\Cp\BotVerification;
use LiveHand\Seo\Cp\Dates;
use LiveHand\Seo\Cp\Identity;
use LiveHand\Seo\Cp\Sitemaps;
use LiveHand\Seo\Publishing\Documents;
use LiveHand\Seo\Publishing\Files;
use LiveHand\Seo\Publishing\Lookups;
use LiveHand\Seo\Publishing\Output;
use LiveHand\Seo\Publishing\PageList;
use LiveHand\Seo\Publishing\Pages;
use LiveHand\Seo\Publishing\Rules;
use LiveHand\Seo\Publishing\TemplatePage;
use LiveHand\Seo\Publishing\TemplatePages;
use LiveHand\Seo\Publishing\Views;
use LiveHand\Seo\Redirects\NotFoundLog;
use LiveHand\Seo\Redirects\Redirects;
use LiveHand\Seo\Engine\Checks\Catalog;
use LiveHand\Seo\Engine\Crawl\CrawlerSilence;
use LiveHand\Seo\Engine\Document\SeoDocument;
use LiveHand\Seo\Engine\NotFound\Suggestion;
use LiveHand\Seo\Engine\Redirect\Redirect;
use LiveHand\Seo\Engine\Redirect\RedirectPath;
use LiveHand\Seo\Engine\Redirect\RedirectResolver;
use LiveHand\Seo\Engine\Redirect\RedirectTrace;
use LiveHand\Seo\Engine\Redirect\RedirectUrl;
use LiveHand\Seo\Engine\Render\HtmlHeadRenderer;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Cp\FindingText;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Cp\AiTraffic;
use LiveHand\Seo\Cp\Findings;
use LiveHand\Seo\Publishing\Markdown;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

/**
 * LiveHand SEO's tools for Craft's MCP server: read-only
 * answers about pages, SEO issues, redirects, 404s, sitemaps, the Doctor's
 * last check and AI traffic, for AI agents working on the site.
 *
 * Every tool runs on the site with what the plugin already stores; none of
 * them changes anything or calls LiveHand. Each requires the permission of
 * the control panel screen it mirrors, and Craft hides tools the MCP user
 * can't use.
 */
final class SeoTools
{
    public function __construct(private readonly McpActor $actor) {}

    /** Added to the instructions `info_get` returns. */
    public const INSTRUCTIONS = <<<'MD'
        ## LiveHand SEO

        The livehand_seo_* tools read the site's SEO as LiveHand SEO serves it; none of them change anything. Use livehand_seo_page for one page's tags, structured data and issues (by URL, path or element ID); livehand_seo_issues for issues across the site (then again with `check` for the pages); livehand_seo_redirect_check before adding a redirect or when an address misbehaves; livehand_seo_not_found for 404s worth redirecting; livehand_seo_sitemaps, livehand_seo_doctor and livehand_seo_ai_traffic for the sitemap, the latest check of the live site, and AI crawler and referral counts. A page's title and description come from its LiveHand SEO field when set, otherwise from the SEO defaults for its site and entry type: to change one page, update that field on the entry; to change many, change the defaults in the control panel (LiveHand → SEO defaults). A page without an entry, such as a list of articles that a template makes, has its values in the control panel too (LiveHand → Pages without an entry).
        MD;

    /** Most rows any list returns at once. */
    private const MAX_LIMIT = 100;

    /** Most pages read per issue when filtering by section. */
    private const SECTION_SCAN = 5000;

    /**
     * A page's SEO as it's served: title, description, canonical, robots,
     * hreflang alternates, Open Graph, X card and structured data, with the
     * SEO issues found on it.
     *
     * @param string|null $url The page's full URL, or its path on the site (with `site`), e.g. `/blog/hello-world`. Give this or `elementId`.
     * @param int|null $elementId An entry ID. Give this or `url`.
     * @param string|null $site A site handle: the site a path or element ID is on. Defaults to the primary site.
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'livehand_seo_page',
        description: 'Returns a page’s SEO tags as LiveHand SEO serves them (title, meta description, canonical URL, robots, hreflang alternates, Open Graph, X card, JSON-LD structured data), the SEO issues found on it, and where to edit it. Look a page up by URL or path, or by element ID.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function page(?string $url = null, ?int $elementId = null, ?string $site = null): array
    {
        $this->authorize();
        if (($url === null || trim($url) === '') === ($elementId === null)) {
            throw new ToolCallException('Provide exactly one of: url, elementId.');
        }
        $element = null;
        if ($elementId !== null) {
            $siteModel = $this->site($site);
            $element = Entry::find()->id($elementId)->siteId($siteModel->id)->status(null)->one();
            if (!$element || !$this->canView($element)) {
                throw new ToolCallException('Element not found.');
            }
            if (!Pages::isPage($element)) {
                throw new ToolCallException('That element has no page of its own, so it has no SEO tags.');
            }
            $siteModel = $element->getSite();
            $path = (string)$element->uri;
        } else {
            [$siteModel, $path] = $this->locate((string)$url, $site, true);
            // Only live pages by address: the same as anyone visiting it gets.
            $element = Lookups::entryAt($siteModel->id, $path);
        }

        $documents = new Documents();
        $isPublic = $element && Pages::isPublic($element);
        [$document, $hasMarkdown] = match (true) {
            !$element => [TemplatePages::document($siteModel, $path), false],
            $isPublic => Views::tags($element),
            default => [$documents->resolve($documents->page($element))->document, false],
        };
        $page = $element ? null : $this->listedPage((int)$siteModel->id, $path);
        $findings = match (true) {
            !Feature::LocalChecks->enabled() => null,
            $element !== null => $documents->preview($element)['findings'],
            $page !== null => $documents->previewPage($siteModel, $page)['findings'],
            default => null,
        };

        return [
            'site' => $siteModel->handle,
            'url' => $element?->getUrl() ?? $document->canonical,
            'element' => $element !== null ? $this->elementSummary($element) : null,
            'pageWithoutEntry' => $page !== null ? $this->pageSummary($page) + ['setByItsTemplate' => $page->own] : null,
            'tags' => $this->documentArray(Output::forEnvironment($document)),
            'issues' => $findings !== null ? array_map(fn(array $finding): array => [
                'check' => $finding['id'],
                'label' => $finding['label'],
                'severity' => $finding['severity'],
                'detail' => $finding['detail'],
                'why' => $finding['why'],
            ], $findings) : null,
            'markdownUrl' => $hasMarkdown && Rules::hasMarkdown()
                ? Markdown::markdownUrl((string)$element->getUrl())
                : null,
            'note' => match (true) {
                $element !== null => null,
                $page !== null => 'No entry lives at this address: a template makes this page. Its title, description and picture are entered at its cpEditUrl. What the template sets itself (setByItsTemplate) isn’t in these tags.',
                default => 'No entry lives at this address, so these are the site’s defaults for a page without one (a template or route). On the page itself, its main heading (h1) goes into the title. To give it a description and put it in the sitemap, add it in the control panel under LiveHand → Pages without an entry.',
            },
        ];
    }

    /**
     * SEO issues across the site: without `check`, every issue with how many
     * pages have it; with `check`, the pages that have that issue.
     *
     * @param string|null $check An issue ID from the list, e.g. `description.missing`, to list its pages.
     * @param string|null $site A site handle. Defaults to all sites.
     * @param string|null $section An entry section handle, to only count or list that section’s entries.
     * @param int $limit Most pages to list (with `check`), up to 100.
     * @param int $offset Pages to skip (with `check`), for paging.
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'livehand_seo_issues',
        description: 'Lists SEO issues LiveHand SEO found on the site’s pages (missing or duplicate titles and descriptions, noindex, broken canonicals, structured data problems…) with how many pages have each, most serious first, and what the site’s identity lacks, which is on every page and fixed once; or the pages with one issue. Filter by site and section.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission(Plugin::PERMISSION_ISSUES)]
    public function issues(
        ?string $check = null,
        ?string $site = null,
        ?string $section = null,
        #[Schema(minimum: 1, maximum: self::MAX_LIMIT)]
        int $limit = 25,
        #[Schema(minimum: 0)]
        int $offset = 0,
    ): array
    {
        $this->authorize(Plugin::PERMISSION_ISSUES);
        $this->requireFeature(Feature::LocalChecks);
        [$siteModel, $siteId] = $this->filterSite($site);
        $findings = app(Findings::class);
        $inSection = $section !== null ? $this->sectionFilter($section, $siteId) : null;

        if ($check === null) {
            $issues = [];
            foreach ($findings->counts($siteId) as $id => $count) {
                if ($inSection !== null) {
                    $count = count(array_filter($findings->pages($id, $siteId, 0, self::SECTION_SCAN)['rows'], $inSection));
                    if ($count === 0) {
                        continue;
                    }
                }
                $presented = FindingText::presentCheck($id);
                $issues[] = ['check' => $id, 'label' => $presented['label'], 'severity' => $presented['severity'], 'why' => $presented['why'], 'pages' => $count];
            }

            return [
                'site' => $siteModel?->handle,
                'section' => $section,
                'checkedPages' => $findings->checkedCount($siteId),
                'issues' => $issues,
                // On every page, and fixed once (LiveHand → Identity).
                'identity' => array_column(app(Identity::class)->gaps($siteId), 'text'),
            ];
        }

        if (!isset(Catalog::all()[$check])) {
            throw new ToolCallException('Unknown issue "' . $check . '". Call livehand_seo_issues without `check` for the IDs.');
        }
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $offset = max(0, $offset);
        $withoutEntry = [];
        if ($inSection !== null) {
            $rows = array_values(array_filter($findings->pages($check, $siteId, 0, self::SECTION_SCAN)['rows'], $inSection));
            $total = count($rows);
            $rows = array_slice($rows, $offset, $limit);
        } else {
            // Pages without an entry come first, as on the screen.
            $all = $findings->templatePagesWith($check, $siteId);
            $withoutEntry = array_slice($all, $offset, $limit);
            $result = $findings->pages($check, $siteId, max(0, $offset - count($all)), $limit - count($withoutEntry));
            $total = $result['total'] + count($all);
            $rows = $result['rows'];
        }
        $elements = $this->elements($rows);
        $rows = array_values(array_filter($rows, fn ($row) => isset($elements[$row['elementId'].':'.$row['siteId']])));
        $presented = FindingText::presentCheck($check);

        return [
            'check' => ['id' => $check, 'label' => $presented['label'], 'severity' => $presented['severity'], 'why' => $presented['why'], 'source' => $presented['sourceUrl'] ?? null],
            'site' => $siteModel?->handle,
            'section' => $section,
            'total' => $total,
            'offset' => $offset,
            'pages' => [
                ...array_map(fn(array $row): array => $this->pageSummary($row['page']) + ['detail' => FindingText::detail($check, $row['data'])], $withoutEntry),
                ...array_map(fn(array $row): array => $this->elementSummary($elements[$row['elementId'] . ':' . $row['siteId']])
                    + ['detail' => FindingText::detail($check, $row['data'])], $rows),
            ],
        ];
    }

    /**
     * What happens at an address on the site: the redirect that answers it
     * (and every step after), or the page there, or a 404.
     *
     * @param string $url A full URL on the site, or a path (with `site`), e.g. `/old-page`.
     * @param string|null $site A site handle, for a path. Defaults to the primary site.
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'livehand_seo_redirect_check',
        description: 'Checks what happens at an address on the site: whether a redirect answers it (with its status code, final destination and every step of a chain), whether it loops or leads nowhere, whether a page lives there, and if it’s a 404, how often it was requested and which pages it could redirect to.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission(Plugin::PERMISSION_REDIRECTS)]
    public function redirectCheck(string $url, ?string $site = null): array
    {
        $this->authorize(Plugin::PERMISSION_REDIRECTS);
        $this->requireFeature(Feature::Redirects);
        [$siteModel, $path] = $this->locate($url, $site);
        $siteId = (int)$siteModel->id;
        $redirects = app(Redirects::class);
        $store = $redirects->store();
        $trace = RedirectResolver::trace($path, (string)$siteId, $store);
        $hasPage = $store->hasPage($path === '' ? '__home__' : $path, (string)$siteId) || $this->isTemplatePage($siteId, $path);
        $match = $trace->match;

        // Redirects only answer where Craft would show a 404, so a page wins.
        $answer = match (true) {
            $hasPage => 'page',
            $trace->outcome === RedirectTrace::SERVED => $match !== null && $match->isGone() ? 'gone' : 'redirect',
            $trace->outcome === RedirectTrace::NO_REDIRECT => 'not-found',
            default => $trace->outcome,
        };
        $unused = $hasPage && $trace->outcome !== RedirectTrace::NO_REDIRECT;
        $out = [
            'site' => $siteModel->handle,
            'path' => '/' . $path,
            'answer' => $answer,
            'explanation' => match ($answer) {
                'redirect' => $match !== null && count($match->chain) > 1 ? 'Redirected, through a chain of ' . count($match->chain) . ' redirects. Point the first straight at the end.' : 'Redirected.',
                'gone' => 'Answered with 410 Gone.',
                'page' => $unused
                    ? 'A page lives here, so the redirect from this address is never used: redirects only answer where there is no page.'
                    : 'A page lives here; no redirect is needed.',
                'not-found' => 'Nothing answers here: visitors get a 404.',
                RedirectTrace::LOOP => 'The redirects lead back to an address already visited: a loop. Visitors get an error.',
                RedirectTrace::TOO_LONG => 'More than ' . RedirectResolver::MAX_HOPS . ' redirects in a row; browsers give up.',
                RedirectTrace::UNAVAILABLE => 'An automatic redirect leads to a page that isn’t live, and nothing answers at its last address.',
                default => null,
            },
            'servingRedirects' => $redirects->isServing(),
            'statusCode' => $hasPage ? null : $match?->statusCode,
            'destination' => !$hasPage && $match !== null && $match->destination !== null ? $redirects->absoluteUrl($match->destination, $siteId) : null,
            // For a page: the redirects that would apply if it went away.
            ($hasPage ? 'unusedChain' : 'chain') => array_map(fn(Redirect $redirect): array => $this->redirectArray($redirect, $siteId), $trace->chain),
        ];

        if ($answer === 'not-found') {
            $row = (array)DB::table('livehandseo_404s')
                ->where(['siteId' => $siteId, 'uriHash' => RedirectPath::hash($path)])->first();
            $out['logged404'] = $row ? [
                'requests' => (int)$row['hitCount'],
                'fromCrawlers' => (int)$row['botHits'],
                'firstRequest' => $this->date($row['firstSeenAt']),
                'lastRequest' => $this->date($row['lastSeenAt']),
                'lastReferrer' => $row['lastReferrer'],
                'ignored' => (bool)$row['ignored'],
            ] : null;
            $out['suggestions'] = $this->suggestions($path, $siteId);
        }

        return $out;
    }

    /**
     * The most requested addresses that end in a 404, with pages each could
     * redirect to.
     *
     * @param string|null $site A site handle. Defaults to all sites.
     * @param string $sort `hits` (most requested), `recent` (most recently requested) or `new` (first seen most recently).
     * @param int $limit Most addresses to return, up to 50.
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'livehand_seo_not_found',
        description: 'Lists addresses on the site that ended in “Page not found” (404), most requested first, with request counts, how many came from crawlers, the last referring page, and up to three pages each could redirect to.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission(Plugin::PERMISSION_REDIRECTS)]
    public function notFound(
        ?string $site = null,
        #[Schema(enum: ['hits', 'recent', 'new'])]
        string $sort = 'hits',
        #[Schema(minimum: 1, maximum: 50)]
        int $limit = 20,
    ): array
    {
        $this->authorize(Plugin::PERMISSION_REDIRECTS);
        $this->requireFeature(Feature::Redirects);
        $this->requireFeature(Feature::NotFoundLog);
        $log = app(NotFoundLog::class);
        [$siteModel, $siteId] = $this->filterSite($site);
        $sort = in_array($sort, ['hits', 'recent', 'new'], true) ? $sort : 'hits';
        $result = $log->list(['siteId' => $siteId, 'sort' => $sort]);
        $rows = array_slice($result['rows'], 0, max(1, min(50, $limit)));

        return [
            'site' => $siteModel?->handle,
            'logging' => $log->isLogging(),
            'total' => $result['total'],
            'addresses' => array_map(function(array $row): array {
                $siteId = (int)$row['siteId'];

                return [
                    'path' => '/' . $row['uri'],
                    'site' => app(Sites::class)->getSiteById($siteId)?->handle,
                    'requests' => (int)$row['hitCount'],
                    'fromCrawlers' => (int)$row['botHits'],
                    'lastRequest' => $this->date($row['lastSeenAt']),
                    'lastReferrer' => $row['lastReferrer'],
                    'suggestions' => $this->suggestions((string)$row['uri'], $siteId),
                ];
            }, $rows),
        ];
    }

    /**
     * Each site's sitemap: its address, the files it lists and how many
     * URLs each has, custom URLs, and IndexNow.
     *
     * @param string|null $site A site handle. Defaults to all sites.
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'livehand_seo_sitemaps',
        description: 'Returns each site’s XML sitemap: its address, every sitemap file with its URL count and last change, custom URLs, and whether IndexNow tells search engines about changes (with its latest submissions).',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission(Plugin::PERMISSION_DEFAULTS)]
    public function sitemaps(?string $site = null): array
    {
        $this->authorize(Plugin::PERMISSION_DEFAULTS);
        $sitemaps = app(Sitemaps::class);
        $sites = $site !== null ? [$this->site($site)] : app(Sites::class)->getAllSites();
        $out = [];
        foreach ($sites as $siteModel) {
            if (!$siteModel->hasUrls || !$this->canAccess($siteModel)) {
                continue;
            }
            $out[] = [
                'site' => $siteModel->handle,
                'url' => rtrim((string)$siteModel->getBaseUrl(), '/') . '/sitemap.xml',
                'files' => array_map(fn(array $group): array => [
                    'name' => $group['name'],
                    'label' => $group['label'],
                    'urls' => $group['count'],
                    'lastModified' => $group['lastModified']?->format(DateTimeInterface::ATOM),
                    'files' => $group['urls'],
                ], $sitemaps->groups($siteModel)),
                // With the pages without an entry that people listed.
                'customUrls' => count(app(Files::class)->customRows($siteModel)),
            ];
        }
        $indexNow = app(IndexNow::class);

        return [
            'enabled' => Plugin::settings()->sitemapsEnabled,
            'sites' => $out,
            'indexNow' => [
                'active' => $indexNow->isActive(),
                'inactiveReason' => $indexNow->inactiveReason(),
                'recent' => array_map(function(array $row): array {
                    $row['dateCreated'] = $this->date($row['dateCreated']);

                    return $row;
                }, array_values(array_filter($indexNow->recent(5), function ($row) {
                    $site = app(Sites::class)->getSiteById((int)$row['siteId']);
                    return $site && $this->canAccess($site);
                }))),
            ],
        ];
    }

    /**
     * The Doctor's latest check of the live site: what's broken or has a
     * problem, URL by URL.
     *
     * @param bool $includeOk Also list the URLs that passed.
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'livehand_seo_doctor',
        description: 'Returns the Doctor’s latest check of the live site over HTTP (pages’ tags as served, robots.txt, sitemaps, llms.txt, HTTPS): when it ran, how many URLs were fine, had a problem or were broken, and what was found at each.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission(Plugin::PERMISSION_ISSUES)]
    public function doctor(bool $includeOk = false): array
    {
        $this->authorize(Plugin::PERMISSION_ISSUES);
        $this->requireFeature(Feature::Doctor);
        $doctor = app(Doctor::class);
        $report = $doctor->current();
        if ($report === null) {
            return ['checked' => false, 'running' => $doctor->isRunning(false), 'note' => 'The Doctor hasn’t checked this copy of the site yet. Run it from ' . Plugin::getInstance()->productName() . ' → Doctor, or with `php craft livehand-seo/doctor`.'];
        }
        $urls = [];
        $counts = array_fill_keys(array_keys($report['counts']), 0);
        foreach ($report['sites'] ?? [] as $siteReport) {
            $site = app(Sites::class)->getSiteById((int)$siteReport['siteId']);
            if (!$site || !$this->canAccess($site)) {
                continue;
            }
            foreach ($siteReport['targets'] ?? [] as $target) {
                if (isset($target['elementId']) && !$this->visibleId((int)$target['elementId'], $site->id)) {
                    continue;
                }
                $counts[$target['verdict']]++;
                if (!$includeOk && ($target['verdict'] ?? '') === 'ok') {
                    continue;
                }
                $urls[] = [
                    'site' => app(Sites::class)->getSiteById((int)($siteReport['siteId'] ?? 0))?->handle,
                    'kind' => $target['kind'] ?? null,
                    'url' => $target['url'] ?? null,
                    'status' => $target['status'] ?? null,
                    'verdict' => $target['verdict'] ?? null,
                    'elementId' => $target['elementId'] ?? null,
                    'findings' => array_map(static fn(array $finding): array => [
                        'id' => $finding['id'],
                        'label' => FindingText::label($finding['id']),
                        'severity' => $finding['severity'] ?? null,
                        'detail' => FindingText::detail($finding['id'], is_array($finding['data'] ?? null) ? $finding['data'] : []),
                    ], array_values(array_filter($target['findings'] ?? [], 'is_array'))),
                ];
            }
        }

        return [
            'checked' => true,
            'running' => $doctor->isRunning(false),
            'dateFinished' => $report['dateFinished'] ?? null,
            'counts' => $counts,
            'urls' => $urls,
        ];
    }

    /**
     * Requests from known crawlers and visits AI assistants referred, for
     * the last 7 or 30 days against the period before.
     *
     * @param string|null $site A site handle. Defaults to all sites.
     * @param int $days 7 or 30.
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'livehand_seo_ai_traffic',
        description: 'Returns AI traffic for the last 7 or 30 days against the period before: requests from AI search, AI assistant and AI training crawlers (and search engines) with what they asked for and what robots.txt tells them, and visits referred by ChatGPT, Perplexity, Claude, Gemini and other assistants, with the pages they landed on. Also says if AI search crawlers stay away though Google comes and robots.txt lets them in.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission(Plugin::PERMISSION_TRAFFIC)]
    public function aiTraffic(
        ?string $site = null,
        #[Schema(enum: AiTraffic::PERIODS)]
        int $days = 30,
    ): array
    {
        $this->authorize(Plugin::PERMISSION_TRAFFIC);
        $this->requireFeature(Feature::BotAnalytics);
        $traffic = app(AiTraffic::class);
        [$siteModel, $siteId] = $this->filterSite($site);
        $days = in_array($days, AiTraffic::PERIODS, true) ? $days : 30;
        $report = $traffic->report($siteId, $days);
        $silence = $traffic->silence(array_map(intval(...), (array)$siteId));

        $crawlers = [];
        foreach ($report['bots'] as $purpose => $rows) {
            foreach ($rows as $row) {
                if ($row['hits'] === 0 && $row['previous'] === 0) {
                    continue;
                }
                $crawlers[] = [
                    'crawler' => $row['bot']->token,
                    'operator' => $row['bot']->operator,
                    'purpose' => $purpose,
                    'requests' => $row['hits'],
                    'previousPeriod' => $row['previous'],
                    'verifiedRequests' => $row['checkable'] ? $row['verified'] : null,
                    'fakeRequests' => $row['checkable'] ? $row['fake'] : null,
                    'askedFor' => $row['kinds'],
                    'errors' => $row['errors'],
                    'allowedByRobotsTxt' => $row['allowed'],
                    'lastSeen' => $row['lastSeenAt']?->format(DateTimeInterface::ATOM),
                    'lastPath' => $row['lastPath'],
                ];
            }
        }

        return [
            'site' => $siteModel?->handle,
            'counting' => $traffic->isCounting(),
            'from' => $report['from'],
            'to' => $report['to'],
            'totals' => $report['totals'],
            'aiCrawlerRequestsByKind' => $report['kinds'],
            'crawlers' => $crawlers,
            'missingAiSearchCrawlers' => $silence === null ? null : [
                'crawlers' => $silence['crawlers'],
                'googleRequests' => $silence['google'],
                'days' => CrawlerSilence::DAYS,
                'note' => 'Google came by in that time and robots.txt lets these in, but no AI search crawler came. A firewall or CDN may turn them away before they reach the site, a cache may answer them, or they haven’t found the site yet.',
            ],
            'checkingCrawlers' => Plugin::getInstance()->hasFeature(Feature::VerifiedBotLog) && app(BotVerification::class)->isEnabled(),
            'requestsStillBeingChecked' => $report['pending'],
            'visitsByAssistant' => $report['sources'],
            'landingPages' => $report['pages'],
            'note' => 'Crawlers are recognized by user agent, which can be faked; Googlebot, Bingbot and Applebot are also checked by reverse and forward DNS when checking is on, and fake requests are left out of requests and totals (see fakeRequests). Visits count only when the assistant sends a referrer or tags the link, so the real number is higher. Pages served by a static cache or CDN aren’t counted.',
        ];
    }

    // Helpers ------------------------------------------------------------------

    private function requireFeature(Feature $feature): void
    {
        if (!Plugin::getInstance()->hasFeature($feature)) {
            throw new ToolCallException('This isn’t included in your LiveHand SEO edition.');
        }
    }

    private function authorize(?string $permission = null): void
    {
        $this->requireFeature(Feature::McpTools);
        $user = $this->actor->user();
        if ($permission && !$user->can($permission)) {
            throw new ToolCallException('Permission denied.');
        }
    }

    private function canAccess(Site $site): bool
    {
        return !app(Sites::class)->isMultiSite() || $this->actor->user()->can("editSite:$site->uid");
    }

    private function canView(ElementInterface $element): bool
    {
        return $this->canAccess($element->getSite()) && Gate::forUser($this->actor->user())->allows('view', $element);
    }

    private function visibleId(int $id, int $siteId): bool
    {
        $entry = Entry::find()->id($id)->siteId($siteId)->status(null)->one();
        return $entry && $this->canView($entry);
    }

    private function site(?string $handle, bool $publicPage = false): Site
    {
        $sites = app(Sites::class);
        $site = $handle ? $sites->getSiteByHandle($handle) : $sites->getPrimarySite();
        if (!$site || (!$publicPage && !$this->canAccess($site))) {
            throw new ToolCallException('Unknown or inaccessible site.');
        }
        return $site;
    }

    /** @return array{?Site, int|list<int>|null} */
    private function filterSite(?string $handle): array
    {
        if ($handle !== null) {
            $site = $this->site($handle);
            return [$site, $site->id];
        }
        $all = app(Sites::class)->getAllSites(true);
        $allowed = $all->filter($this->canAccess(...));
        if ($allowed->isEmpty()) {
            throw new ToolCallException('No accessible sites.');
        }
        return [null, $allowed->count() === $all->count() ? null : $allowed->pluck('id')->values()->all()];
    }

    private function locate(string $url, ?string $site, bool $publicPage = false): array
    {
        $url = trim($url);
        if (!RedirectPath::isAbsolute($url)) {
            return [$this->site($site, $publicPage), RedirectPath::normalizeKeepCase($url)];
        }
        $located = RedirectUrl::locate($url, Redirects::siteUrls());
        $siteModel = $located !== null ? app(Sites::class)->getSiteById((int)$located[0]) : null;
        if ($siteModel === null || (!$publicPage && !$this->canAccess($siteModel))) {
            throw new ToolCallException('That URL isn’t on any of this Craft install’s sites.');
        }

        return [$siteModel, RedirectPath::normalizeKeepCase($located[1])];
    }

    /** @return callable(array{elementId: int, siteId: int, data: array<string, mixed>}): bool */
    private function sectionFilter(string $handle, int|array|null $siteId): callable
    {
        $section = app(Sections::class)->getSectionByHandle($handle) ?? throw new ToolCallException('Unknown section "' . $handle . '".');
        $ids = array_flip(array_map('intval', Entry::find()->sectionId($section->id)->siteId($siteId ?? '*')->status(null)->unique()->ids()));

        return static fn(array $row): bool => isset($ids[$row['elementId']]);
    }

    /**
     * @param list<array{elementId: int, siteId: int, data: array<string, mixed>}> $rows
     * @return array<string, Entry>
     */
    private function elements(array $rows): array
    {
        $idsBySite = [];
        foreach ($rows as $row) {
            $idsBySite[$row['siteId']][] = $row['elementId'];
        }
        $out = [];
        foreach ($idsBySite as $siteId => $ids) {
            foreach (Entry::find()->id($ids)->siteId($siteId)->status(null)->all() as $element) {
                if ($this->canView($element)) {
                    $out[$element->id . ':' . $siteId] = $element;
                }
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function elementSummary(Entry $element): array
    {
        return [
            'id' => (int)$element->id,
            'type' => $element::displayName(),
            'title' => (string)$element,
            'site' => $element->getSite()->handle,
            'uri' => $element->uri,
            'url' => $element->getUrl(),
            'status' => $element->getStatus(),
            'cpEditUrl' => $element->getCpEditUrl(),
        ];
    }

    /** The page without an entry at an address, if somebody listed it (see PageList). */
    private function listedPage(int $siteId, string $path): ?TemplatePage
    {
        $page = Feature::TemplatePages->enabled() ? PageList::at($siteId, $path) : null;

        return $page?->state === TemplatePage::LISTED ? $page : null;
    }

    /** Whether a page without an entry answers at an address: somebody has seen it there. */
    private function isTemplatePage(int $siteId, string $path): bool
    {
        $page = Feature::TemplatePages->enabled() ? PageList::at($siteId, $path) : null;

        return $page?->template !== null && PageList::gone([$page]) === [];
    }

    /** @return array<string, mixed> */
    private function pageSummary(TemplatePage $page): array
    {
        return [
            'id' => null,
            'type' => 'Page without an entry',
            'title' => $page->label() ?? 'Homepage',
            'site' => app(Sites::class)->getSiteById($page->siteId)?->handle,
            'uri' => $page->uri,
            'url' => PageList::url($page),
            'template' => $page->template,
            'cpEditUrl' => PageList::editUrl($page),
        ];
    }

    /** @return array<string, mixed> */
    private function documentArray(SeoDocument $document): array
    {
        $data = $document->toArray();
        unset($data['v'], $data['jsonLd'], $data['extraTags']);
        $data['robots'] = $document->robots->isDefault() ? null : $document->robots->toString();
        $data['noindex'] = !$document->robots->index;
        $data['nofollow'] = !$document->robots->follow;
        $data['jsonLd'] = $document->jsonLd !== [] ? HtmlHeadRenderer::jsonLdGraph($document->jsonLd) : null;

        return $data;
    }

    /** @return array<string, mixed> */
    private function redirectArray(Redirect $redirect, int $siteId): array
    {
        // The last address of a page which isn't live is only for people who may view that page.
        $page = $redirect->elementId !== null ? app(Elements::class)->getElementById((int)$redirect->elementId, null, $siteId) : null;

        return [
            'id' => $redirect->id !== null ? (int)$redirect->id : null,
            'from' => $redirect->source,
            'to' => $page !== null && !$this->canView($page) ? null : $redirect->destination,
            'statusCode' => $redirect->statusCode,
            'matchType' => $redirect->matchType->value,
            'automatic' => $redirect->isAutomatic(),
            'allSites' => $redirect->siteId === null,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function suggestions(string $path, int $siteId): array
    {
        $out = [];
        foreach (app(NotFoundLog::class)->suggestions($path, $siteId) as $suggestion) {
            $id = $suggestion->candidate->elementId;
            if ($id !== null && $this->visibleId((int)$id, $siteId)) {
                $out[] = $this->suggestionArray($suggestion);
            }
        }
        return $out;
    }

    private function suggestionArray(Suggestion $suggestion): array
    {
        return [
            'path' => '/' . ltrim($suggestion->candidate->uri, '/'),
            'title' => $suggestion->candidate->title,
            'elementId' => $suggestion->candidate->elementId !== null ? (int)$suggestion->candidate->elementId : null,
            'reason' => $suggestion->reason,
        ];
    }

    private function date(mixed $value): ?string
    {
        return Dates::local($value)?->format(DateTimeInterface::ATOM);
    }
}
