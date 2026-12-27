<?php

declare(strict_types=1);

namespace LiveHand\Seo\Redirects;

use LiveHand\Seo\Feature;
use LiveHand\Seo\Api\GraphQl;
use LiveHand\Seo\Cp\CraftRedirectRules;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Http\Controllers\ProjectConfigRouteController;
use CraftCms\Cms\Route\ProjectConfigRoutes;
use CraftCms\Cms\Route\Routes;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateResolver;
use DateTime;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LiveHand\Seo\Engine\Checks\Severity;
use LiveHand\Seo\Engine\Redirect\RedirectHealth;
use LiveHand\Seo\Engine\Redirect\RedirectIssue;
use LiveHand\Seo\Engine\Redirect\RedirectPath;
use LiveHand\Seo\Engine\Redirect\RedirectResolver;
use LiveHand\Seo\Engine\Redirect\RedirectStore;
use LiveHand\Seo\Engine\Redirect\RedirectUsage;
use LiveHand\Seo\Publishing\FailSafe;
use LiveHand\Seo\Publishing\Files;
use LiveHand\Seo\Publishing\Later;
use LiveHand\Seo\Publishing\PageCache;
use Throwable;
use function CraftCms\Cms\t;

final class RedirectChecks
{
    public const CACHE_TAG = 'livehand-seo:redirect-checks';
    private const CACHE_KEY = 'livehand-seo:redirect-checks';
    private const CACHE_SECONDS = 3600;

    /** Issue codes, most serious first: the order of the summary. */
    public const CODES = [
        RedirectIssue::LOOP,
        RedirectIssue::TOO_LONG,
        RedirectIssue::BROKEN,
        RedirectIssue::UNAVAILABLE,
        RedirectIssue::SHADOWED,
        RedirectIssue::OVERLAPPED,
        RedirectIssue::CHAIN,
        RedirectIssue::OWN_SITE_URL,
        RedirectIssue::TEMPORARY,
        RedirectIssue::UNUSED,
        self::LIVE_ERROR,
    ];

    /** The Doctor followed it and it ended in an error (see liveIssues()). */
    public const LIVE_ERROR = 'live-error';

    /** Codes whose fix can be applied to all of them at once (never a delete of used redirects). */
    public const FIX_ALL_CODES = [
        RedirectIssue::SHADOWED,
        RedirectIssue::CHAIN,
        RedirectIssue::OWN_SITE_URL,
        RedirectIssue::TEMPORARY,
    ];

    private bool $pending = false;

    /** @var array<string, bool> */
    private array $answered = [];

    private ?bool $isCounted = null;

    public function isChecking(): bool
    {
        return Feature::Redirects->enabled() && Feature::RedirectChecks->enabled();
    }

    public function report(bool $fresh = false): array
    {
        // A page changed earlier in this request: don't serve the old report.
        $this->flushPending();
        if (!$fresh) {
            $cached = Cache::get(self::CACHE_KEY);
            if (is_array($cached) && isset($cached['checkedAt'], $cached['issues'])) {
                /** @var array{checkedAt: int, checked: int, issues: array<int, list<array{code: string, severity: string, fix: string|null, fixDestination: string|null, example?: string|null}>>} $cached */
                return $this->withLiveIssues($cached);
            }
        }

        $report = $this->run();
        Cache::put(self::CACHE_KEY, $report, self::CACHE_SECONDS);

        return $this->withLiveIssues($report);
    }

    public static function liveSignature(array $row): string
    {
        return sha1(implode("\n", [(string)$row['source'], (string)($row['destination'] ?? ''), (string)$row['statusCode'], (string)($row['elementId'] ?? '')]));
    }

    /**
     * Adds the redirects the Doctor's latest check found ending in an error,
     * as long as they haven't changed since.
     *
     * @param array{checkedAt: int, checked: int, issues: array<int, list<array<string, mixed>>>} $report
     * @return array{checkedAt: int, checked: int, issues: array<int, list<array<string, mixed>>>}
     */
    private function withLiveIssues(array $report): array
    {
        $found = [];
        $json = DB::table('livehandseo_doctor_runs')->orderByDesc('dateCreated')->orderByDesc('id')->value('report');
        $latest = is_string($json) ? json_decode($json, true) : null;
        foreach ($latest['sites'] ?? [] as $site) {
            foreach ($site['targets'] ?? [] as $target) {
                foreach (($target['kind'] ?? '') === 'redirects' ? $target['findings'] : [] as $finding) {
                    $data = $finding['data'] ?? [];
                    if (isset($data['redirectId'], $data['checked'])) {
                        $found[(int)$data['redirectId']] ??= $data;
                    }
                }
            }
        }
        if ($found === []) {
            return $report;
        }
        $rows = DB::table('livehandseo_redirects')->whereIn('id', array_keys($found))->where('enabled', true)->get();
        foreach ($rows as $record) {
            $row = (array)$record;
            $data = $found[(int)$row['id']];
            $known = array_column($report['issues'][(int)$row['id']] ?? [], 'code');
            if ($data['checked'] !== self::liveSignature($row) || array_intersect($known, [RedirectIssue::BROKEN, RedirectIssue::LOOP, RedirectIssue::TOO_LONG, RedirectIssue::UNAVAILABLE]) !== []) {
                // Changed since it was followed, or the site's own checks already say why it fails.
                continue;
            }
            $report['issues'][(int)$row['id']][] = [
                'code' => self::LIVE_ERROR,
                'severity' => Severity::Warning->value,
                'fix' => null,
                'fixDestination' => null,
                'endedAt' => (string)($data['destination'] ?? ''),
                'endedWith' => self::endedWith($data),
            ];
        }

        return $report;
    }

    /** @param array<string, mixed> $data */
    public static function endedWith(array $data): string
    {
        return match (true) {
            ($data['reason'] ?? '') === 'loop' => t('a loop'),
            ($data['reason'] ?? '') !== '' => t('too many redirects'),
            (int)($data['status'] ?? 0) === 0 => t('no answer'),
            default => t('HTTP {status}', ['status' => (int)$data['status']]),
        };
    }

    /** Drops the cached report; the next view checks again. */
    public function invalidate(): void
    {
        $this->pending = false;
        $this->answered = [];
        $this->isCounted = null;
        Cache::forget(self::CACHE_KEY);
        PageCache::purge([self::CACHE_TAG]);
    }

    /** Once for all the pages which a request, command or job moves. */
    public function invalidateLater(): void
    {
        $this->pending = true;
        $this->answered = [];
        Later::run('livehand-seo:redirects', function () {
            $this->flushPending();
            PageCache::send();
        });
    }

    private function flushPending(): void
    {
        if ($this->pending) {
            $this->invalidate();
        }
    }

    /**
     * How many redirects have each issue, most serious first.
     *
     * @param array{issues: array<int, list<array{code: string}>>} $report
     * @return array<string, int>
     */
    public static function counts(array $report): array
    {
        $counts = array_fill_keys(self::CODES, 0);
        foreach ($report['issues'] as $issues) {
            foreach ($issues as $issue) {
                $counts[$issue['code']] = ($counts[$issue['code']] ?? 0) + 1;
            }
        }

        return array_filter($counts);
    }

    /**
     * @param array{issues: array<int, list<array{code: string}>>} $report
     * @return list<int>
     */
    public static function idsWith(array $report, string $code): array
    {
        $ids = [];
        foreach ($report['issues'] as $id => $issues) {
            foreach ($issues as $issue) {
                if ($issue['code'] === $code) {
                    $ids[] = (int)$id;
                    break;
                }
            }
        }

        return $ids;
    }

    /**
     * Checks one redirect against the live database, as it is right now.
     *
     * @param array<string, mixed> $row
     * @return list<RedirectIssue>
     */
    public function checkRow(array $row, ?RedirectStore $store = null): array
    {
        $redirect = Redirects::fromRow($row);
        if ($redirect === null || !(bool)$row['enabled']) {
            return [];
        }

        return RedirectHealth::check(
            $redirect,
            $store ?? app(Redirects::class)->store(),
            $this->answers(...),
            $this->usage($row),
            // One for all sites is followed on each site which visitors can open.
            $row['siteId'] === null ? app(Sites::class)->getAllSites(false)->where('hasUrls', true)
                ->map(static fn (Site $site) => (string)$site->id)->values()->all() : [],
        );
    }

    /**
     * Applies the one-click fix for an issue, checked again first so a stale
     * report can't make a wrong change.
     *
     * @return bool whether a fix was applied
     */
    public function fix(int $id, string $code): bool
    {
        $redirects = app(Redirects::class);
        $row = $redirects->getRow($id);
        if ($row === null) {
            return false;
        }
        $issue = null;
        foreach ($this->checkRow($row) as $candidate) {
            if ($candidate->code === $code && $candidate->fix !== null) {
                $issue = $candidate;
                break;
            }
        }
        if ($issue === null) {
            return false;
        }

        if ($issue->fix === RedirectIssue::FIX_DELETE) {
            return $redirects->delete($id);
        }
        // Changing a destination or status code makes a redirect a fixed one,
        // so it's never done to an automatic redirect (none get these fixes).
        if ($row['elementId'] !== null) {
            return false;
        }
        $values = [
            'id' => $id,
            'siteId' => $row['siteId'] !== null ? (int)$row['siteId'] : null,
            'source' => (string)$row['source'],
            'destination' => (string)$row['destination'],
            'statusCode' => (int)$row['statusCode'],
            'enabled' => (bool)$row['enabled'],
            // A pattern stays the pattern it is.
            'matchType' => (string)$row['matchType'],
            'priority' => (int)($row['priority'] ?? 0),
        ];
        if ($issue->fix === RedirectIssue::FIX_DESTINATION && $issue->fixDestination !== null) {
            $values['destination'] = $issue->fixDestination;
        } elseif ($issue->fix === RedirectIssue::FIX_PERMANENT) {
            $values['statusCode'] = $values['statusCode'] === 307 ? 308 : 301;
        } else {
            return false;
        }

        return $redirects->saveManual($values) === [];
    }

    /**
     * Applies a fix to every redirect with the issue.
     *
     * @return int how many were fixed
     */
    public function fixAll(string $code): int
    {
        if (!in_array($code, self::FIX_ALL_CODES, true)) {
            return 0;
        }
        $fixed = 0;
        foreach (self::idsWith($this->report(true), $code) as $id) {
            $fixed += $this->fix($id, $code) ? 1 : 0;
        }

        return $fixed;
    }

    // Labels -----------------------------------------------------------------

    public static function label(string $code): string
    {
        return match ($code) {
            RedirectIssue::LOOP => t('Loop'),
            RedirectIssue::TOO_LONG => t('Too many steps'),
            RedirectIssue::BROKEN => t('Leads nowhere'),
            RedirectIssue::UNAVAILABLE => t('Page not live'),
            RedirectIssue::SHADOWED => t('Hidden by a page'),
            RedirectIssue::OVERLAPPED => t('Overlapped by another pattern'),
            RedirectIssue::CHAIN => t('Chain'),
            RedirectIssue::OWN_SITE_URL => t('Full URL to this site'),
            RedirectIssue::TEMPORARY => t('Temporary for months'),
            RedirectIssue::UNUSED => t('Unused for a year'),
            self::LIVE_ERROR => t('Ends in an error'),
            default => $code,
        };
    }

    public static function description(string $code): string
    {
        return match ($code) {
            RedirectIssue::LOOP => t('The redirects lead back to where they started, so visitors get “Page not found”.'),
            RedirectIssue::TOO_LONG => t('More than {count} redirects in a row, so visitors get “Page not found”.', ['count' => RedirectResolver::MAX_HOPS]),
            RedirectIssue::BROKEN => t('It leads to an address on this site where nothing answers.'),
            RedirectIssue::UNAVAILABLE => t('Its page is disabled or deleted, so the old address shows “Page not found”.'),
            RedirectIssue::SHADOWED => t('A page answers at the old address, so the redirect is never used.'),
            RedirectIssue::OVERLAPPED => t('Another pattern is tried first and answers addresses this one matches, so this one isn’t used for them. If this one should win, give it a higher priority.'),
            RedirectIssue::CHAIN => t('It leads to another redirect. Pointing it straight at the end saves visitors and search engines a step.'),
            RedirectIssue::OWN_SITE_URL => t('It uses a full URL to this site, which breaks if the domain changes. A path keeps working.'),
            RedirectIssue::TEMPORARY => t('A temporary redirect still in use after {days} days is probably meant to be permanent.', ['days' => RedirectHealth::TEMPORARY_DAYS]),
            RedirectIssue::UNUSED => t('No one has used it in a year. It may be safe to delete.'),
            self::LIVE_ERROR => t('When the Doctor last followed it, it ended in an error, so visitors who use it land on an error page. Point it somewhere that works, or delete it.'),
            default => '',
        };
    }

    public static function severityLabel(string $severity): string
    {
        return match ($severity) {
            Severity::Critical->value => t('Broken'),
            Severity::Warning->value => t('Problem'),
            Severity::Opportunity->value => t('Could be better'),
            default => t('Note'),
        };
    }

    /**
     * What fixing every redirect with the issue does, as a question for the
     * confirm dialog.
     */
    public static function fixAllQuestion(string $code, int $count): string
    {
        return match ($code) {
            RedirectIssue::SHADOWED => t('Delete {count, plural, =1{1 redirect} other{# redirects}} that a page hides? They’re never used.', ['count' => $count]),
            RedirectIssue::CHAIN => t('Point {count, plural, =1{the redirect} other{the # redirects}} in a chain straight at {count, plural, =1{its} other{their}} final address, where it can be worked out?', ['count' => $count]),
            RedirectIssue::OWN_SITE_URL => t('Change {count, plural, =1{1 redirect’s} other{# redirects’}} new address from a full URL to a path on this site?', ['count' => $count]),
            RedirectIssue::TEMPORARY => t('Make {count, plural, =1{1 temporary redirect} other{# temporary redirects}} permanent (301)?', ['count' => $count]),
            default => t('Fix all {count, plural, =1{1 redirect} other{# redirects}} with “{label}”?', ['count' => $count, 'label' => self::label($code)]),
        };
    }

    /** @param array{fix: string|null, fixDestination: string|null, example?: string|null} $issue */
    public static function fixLabel(array $issue): ?string
    {
        return match ($issue['fix']) {
            RedirectIssue::FIX_DESTINATION => t('Point to {destination}', ['destination' => self::shortDestination((string)$issue['fixDestination'])]),
            RedirectIssue::FIX_PERMANENT => t('Make permanent'),
            RedirectIssue::FIX_DELETE => t('Delete it'),
            default => null,
        };
    }

    // Running ----------------------------------------------------------------

    /** @return array{checkedAt: int, checked: int, issues: array<int, list<array{code: string, severity: string, fix: string|null, fixDestination: string|null, example?: string|null}>>} */
    private function run(): array
    {
        $this->answered = [];
        $this->isCounted = null;
        $rows = DB::table('livehandseo_redirects')->where('enabled', true)->orderBy('id')->get()
            ->map(static fn ($row) => (array)$row)->all();
        $store = new RedirectSnapshot($rows);

        $issues = [];
        foreach ($rows as $row) {
            $found = $this->checkRow($row, $store);
            if ($found !== []) {
                $issues[(int)$row['id']] = array_map(static fn(RedirectIssue $issue): array => [
                    'code' => $issue->code,
                    'severity' => $issue->severity->value,
                    'fix' => $issue->fix,
                    'fixDestination' => $issue->fixDestination,
                    'example' => $issue->example,
                ], $found);
            }
        }

        return ['checkedAt' => time(), 'checked' => count($rows), 'issues' => $issues];
    }

    /**
     * Whether something on the site serves a path that has no page: a
     * route, a public template, a file in the web root, one of ours, or a
     * Craft trigger (actions, the control panel). They all see capitals.
     * When in doubt, it does: a false "leads nowhere" is worse than a
     * missed one. Also used by the SEO checks, for canonical URLs.
     *
     * @param string $path as RedirectPath::normalizeKeepCase() gives it
     */
    public function answers(string $path, ?string $siteId): bool
    {
        $site = $siteId !== null ? app(Sites::class)->getSiteById((int)$siteId) : app(Sites::class)->getPrimarySite();
        if ($site === null) {
            return true;
        }
        $key = $site->id . '|' . $path;

        return $this->answered[$key] ??= $this->computeAnswers($path, $site);
    }

    private function computeAnswers(string $path, Site $site): bool
    {
        try {
            $routes = app(Routes::class);
            $first = explode('/', $path)[0];
            if (in_array($first, array_filter([$routes->actionTriggerRoutePrefix(), $routes->cpTriggerRoutePrefix()]), true)
                || self::isFile($path, $site) || CraftRedirectRules::matchPath($path, $site) !== null) {
                return true;
            }
            // Inspect registered routes without dispatching a second request.
            $request = CraftRedirectRules::request($site, $path);
            if (app(ProjectConfigRoutes::class)->match($request, $site->uid) !== null) {
                return true;
            }
            // A route can also have the site's folder in its own address.
            $requests = $request->getBasePath() === '' ? [$request] : [$request, Request::create($request->url())];
            foreach (app('router')->getRoutes()->getRoutesByMethod()['GET'] ?? [] as $route) {
                $controller = $route->isFallback ? ProjectConfigRouteController::class : $route->getControllerClass();
                if ($controller !== ProjectConfigRouteController::class && array_any($requests, $route->matches(...))) {
                    return true;
                }
            }
            // Our own are only there if they're turned on and have something in them.
            $files = app(Files::class);
            return $files->read($site, $path) !== null || $files->markdown($site, $path) !== null
                || (!Cms::config()->headlessMode && $this->isTemplate($path, $site));
        } catch (Throwable $error) {
            FailSafe::report($error);
            return true;
        }
    }

    private static function isFile(string $path, Site $site): bool
    {
        if ($path === '' || str_contains($path, '..')) {
            return false;
        }
        $folder = trim((string)parse_url((string)$site->getBaseUrl(), PHP_URL_PATH), '/');
        $file = public_path(ltrim("$folder/$path", '/'));

        return is_file($file) || is_file("$file/index.html");
    }

    /** The home page can be one too. */
    private function isTemplate(string $path, Site $site): bool
    {
        return $this->withSite($site, static fn(): bool => app(TemplateResolver::class)->exists($path, TemplateMode::Site, true));
    }

    /**
     * Runs a callback as if on a site's page (routes and templates can be
     * per site), then puts the current site back.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withSite(Site $site, callable $callback): mixed
    {
        $sites = app(Sites::class);
        $current = $sites->getCurrentSite();
        if ((int)$current->id === (int)$site->id) {
            return $callback();
        }
        $sites->setCurrentSite($site);
        try {
            return $callback();
        } finally {
            $sites->setCurrentSite($current);
        }
    }

    // Helpers ----------------------------------------------------------------

    /**
     * Whether every use of a redirect is counted. A front end which asks for them,
     * on a headless site or through GraphQL, doesn't say who follows them.
     */
    private function isCounted(): bool
    {
        return $this->isCounted ??= !Cms::config()->headlessMode
            && !array_any(app(Gql::class)->getSchemas(), static fn (GqlSchema $schema) => $schema->has(GraphQl::REDIRECTS_COMPONENT.':read'));
    }

    /** @param array<string, mixed> $row */
    private function usage(array $row): ?RedirectUsage
    {
        $created = self::date($row['dateCreated'] ?? null);
        if ($created === null) {
            return null;
        }
        $now = new DateTime('now', new DateTimeZone('UTC'));
        $lastHit = self::date($row['lastHitAt'] ?? null);

        return new RedirectUsage(
            max(0, (int)$created->diff($now)->days),
            (int)($row['hitCount'] ?? 0),
            $lastHit !== null ? max(0, (int)$lastHit->diff($now)->days) : null,
            $this->isCounted(),
        );
    }

    private static function shortDestination(string $destination): string
    {
        $destination = RedirectPath::isAbsolute($destination) ? $destination : '/' . ltrim($destination, '/');

        return Str::limit($destination, 60);
    }

    private static function date(mixed $value): ?DateTime
    {
        return is_string($value) && $value !== '' ? new DateTime($value, new DateTimeZone('UTC')) : null;
    }
}
