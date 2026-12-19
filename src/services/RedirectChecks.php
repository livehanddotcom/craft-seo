<?php

namespace livehand\seo\services;

use Craft;
use craft\db\Query;
use craft\events\RegisterUrlRulesEvent;
use craft\helpers\StringHelper;
use craft\models\Site;
use craft\services\ProjectConfig;
use craft\web\UrlManager;
use craft\web\UrlRule;
use craft\web\View;
use DateTime;
use DateTimeZone;
use livehand\seo\db\Table;
use livehand\seo\helpers\CraftRedirectRules;
use livehand\seo\engine\Checks\Severity;
use livehand\seo\engine\Redirect\RedirectHealth;
use livehand\seo\engine\Redirect\RedirectIssue;
use livehand\seo\engine\Redirect\RedirectPath;
use livehand\seo\engine\Redirect\RedirectResolver;
use livehand\seo\engine\Redirect\RedirectStore;
use livehand\seo\engine\Redirect\RedirectUrl;
use livehand\seo\engine\Redirect\RedirectUsage;
use livehand\seo\Feature;
use livehand\seo\helpers\RedirectSnapshot;
use livehand\seo\Plugin;
use Throwable;
use yii\base\Application;
use yii\base\Component;
use yii\base\Event;
use yii\caching\TagDependency;
use yii\queue\cli\Queue as CliQueue;

/**
 * Redirect health checks: every enabled redirect traced the way a visitor
 * would follow it (see the engine's RedirectHealth), with one-click fixes.
 *
 * The full report is cached for an hour and dropped whenever a redirect
 * changes or a page is saved, moved, deleted or restored, so the CP list
 * stays current without checking on every view. Hit counts don't drop it:
 * "unused" and "temporary" only move by the day.
 */
class RedirectChecks extends Component
{
    public const CACHE_TAG = 'livehand-seo:redirects';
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

    private bool $flushRegistered = false;

    /** @var array<string, bool> whether something answers, by "siteId|path", for one run */
    private array $answered = [];

    /** @var array<int, list<string>> compiled site URL rules by site ID, for one run */
    private array $rules = [];

    public function isChecking(): bool
    {
        $plugin = Plugin::getInstance();

        return $plugin->hasFeature(Feature::Redirects) && $plugin->hasFeature(Feature::RedirectChecks);
    }

    /**
     * Issues for every enabled redirect that has any, by redirect ID.
     *
     * @return array{checkedAt: int, checked: int, issues: array<int, list<array{code: string, severity: string, fix: string|null, fixDestination: string|null, example?: string|null}>>}
     */
    public function report(bool $fresh = false): array
    {
        $cache = Craft::$app->getCache();
        // A page changed earlier in this request: don't serve the old report.
        $this->flushPending();
        if (!$fresh) {
            $cached = $cache->get(self::CACHE_KEY);
            if (is_array($cached) && isset($cached['checkedAt'], $cached['issues'])) {
                /** @var array{checkedAt: int, checked: int, issues: array<int, list<array{code: string, severity: string, fix: string|null, fixDestination: string|null, example?: string|null}>>} $cached */
                return $this->withLiveIssues($cached);
            }
        }

        $report = $this->run();
        $cache->set(self::CACHE_KEY, $report, self::CACHE_SECONDS, new TagDependency(['tags' => [self::CACHE_TAG]]));

        return $this->withLiveIssues($report);
    }

    /**
     * What a redirect was when the Doctor followed it: its result is shown
     * only while the redirect is still the same.
     *
     * @param array<string, mixed> $row
     */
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
        foreach (Plugin::getInstance()->getDoctor()->latest()['sites'] ?? [] as $site) {
            foreach ($site['targets'] ?? [] as $target) {
                foreach (($target['kind'] ?? '') === Doctor::KIND_REDIRECTS ? $target['findings'] : [] as $finding) {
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
        $rows = (new Query())->select(['id', 'source', 'destination', 'statusCode', 'elementId'])
            ->from(Table::REDIRECTS)->where(['id' => array_keys($found), 'enabled' => true])->all();
        foreach ($rows as $row) {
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
            ($data['reason'] ?? '') === 'loop' => Craft::t('livehand-seo', 'a loop'),
            ($data['reason'] ?? '') !== '' => Craft::t('livehand-seo', 'too many redirects'),
            (int)($data['status'] ?? 0) === 0 => Craft::t('livehand-seo', 'no answer'),
            default => Craft::t('livehand-seo', 'HTTP {status}', ['status' => (int)$data['status']]),
        };
    }

    /** Drops the cached report; the next view checks again. */
    public function invalidate(): void
    {
        $this->pending = false;
        TagDependency::invalidate(Craft::$app->getCache(), self::CACHE_TAG);
    }

    /**
     * Drops the cached report once, at the end of the request (or before a
     * queue worker's next job): a resave of thousands of pages writes the
     * cache once, not once per page and site.
     */
    public function invalidateLater(): void
    {
        if ($this->pending) {
            return;
        }
        $this->pending = true;
        if (!$this->flushRegistered) {
            $this->flushRegistered = true;
            $flush = function(): void {
                if ($this->pending) {
                    $this->invalidate();
                }
            };
            Craft::$app->on(Application::EVENT_AFTER_REQUEST, $flush);
            Craft::$app->getQueue()->on(CliQueue::EVENT_WORKER_LOOP, $flush);
        }
    }

    /** Drops the report now if a page change in this request is waiting to. */
    public function flushPending(): void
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
            $store ?? Plugin::getInstance()->getRedirects()->store(),
            fn(string $path, ?string $siteId): bool => $this->answers($path, $siteId),
            self::usage($row),
            $this->baseUrl($row['siteId'] !== null ? (int)$row['siteId'] : null),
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
        $redirects = Plugin::getInstance()->getRedirects();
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
            $values['destination'] = $this->siteRelative($issue->fixDestination, $values['siteId']);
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
            RedirectIssue::LOOP => Craft::t('livehand-seo', 'Loop'),
            RedirectIssue::TOO_LONG => Craft::t('livehand-seo', 'Too many steps'),
            RedirectIssue::BROKEN => Craft::t('livehand-seo', 'Leads nowhere'),
            RedirectIssue::UNAVAILABLE => Craft::t('livehand-seo', 'Page not live'),
            RedirectIssue::SHADOWED => Craft::t('livehand-seo', 'Hidden by a page'),
            RedirectIssue::OVERLAPPED => Craft::t('livehand-seo', 'Overlapped by another pattern'),
            RedirectIssue::CHAIN => Craft::t('livehand-seo', 'Chain'),
            RedirectIssue::OWN_SITE_URL => Craft::t('livehand-seo', 'Full URL to this site'),
            RedirectIssue::TEMPORARY => Craft::t('livehand-seo', 'Temporary for months'),
            RedirectIssue::UNUSED => Craft::t('livehand-seo', 'Unused for a year'),
            self::LIVE_ERROR => Craft::t('livehand-seo', 'Ends in an error'),
            default => $code,
        };
    }

    public static function description(string $code): string
    {
        return match ($code) {
            RedirectIssue::LOOP => Craft::t('livehand-seo', 'The redirects lead back to where they started, so visitors get “Page not found”.'),
            RedirectIssue::TOO_LONG => Craft::t('livehand-seo', 'More than {count} redirects in a row, so visitors get “Page not found”.', ['count' => RedirectResolver::MAX_HOPS]),
            RedirectIssue::BROKEN => Craft::t('livehand-seo', 'It leads to an address on this site where nothing answers.'),
            RedirectIssue::UNAVAILABLE => Craft::t('livehand-seo', 'Its page is disabled or deleted, so the old address shows “Page not found”.'),
            RedirectIssue::SHADOWED => Craft::t('livehand-seo', 'A page answers at the old address, so the redirect is never used.'),
            RedirectIssue::OVERLAPPED => Craft::t('livehand-seo', 'Another pattern is tried first and answers addresses this one matches, so this one isn’t used for them. If this one should win, give it a higher priority.'),
            RedirectIssue::CHAIN => Craft::t('livehand-seo', 'It leads to another redirect. Pointing it straight at the end saves visitors and search engines a step.'),
            RedirectIssue::OWN_SITE_URL => Craft::t('livehand-seo', 'It uses a full URL to this site, which breaks if the domain changes. A path keeps working.'),
            RedirectIssue::TEMPORARY => Craft::t('livehand-seo', 'A temporary redirect still in use after {days} days is probably meant to be permanent.', ['days' => RedirectHealth::TEMPORARY_DAYS]),
            RedirectIssue::UNUSED => Craft::t('livehand-seo', 'No one has used it in a year. It may be safe to delete.'),
            self::LIVE_ERROR => Craft::t('livehand-seo', 'When the Doctor last followed it, it ended in an error, so visitors who use it land on an error page. Point it somewhere that works, or delete it.'),
            default => '',
        };
    }

    public static function severityLabel(string $severity): string
    {
        return match ($severity) {
            Severity::Critical->value => Craft::t('livehand-seo', 'Broken'),
            Severity::Warning->value => Craft::t('livehand-seo', 'Problem'),
            Severity::Opportunity->value => Craft::t('livehand-seo', 'Could be better'),
            default => Craft::t('livehand-seo', 'Note'),
        };
    }

    /**
     * What fixing every redirect with the issue does, as a question for the
     * confirm dialog.
     */
    public static function fixAllQuestion(string $code, int $count): string
    {
        return match ($code) {
            RedirectIssue::SHADOWED => Craft::t('livehand-seo', 'Delete {count, plural, =1{1 redirect} other{# redirects}} that a page hides? They’re never used.', ['count' => $count]),
            RedirectIssue::CHAIN => Craft::t('livehand-seo', 'Point {count, plural, =1{the redirect} other{the # redirects}} in a chain straight at {count, plural, =1{its} other{their}} final address, where it can be worked out?', ['count' => $count]),
            RedirectIssue::OWN_SITE_URL => Craft::t('livehand-seo', 'Change {count, plural, =1{1 redirect’s} other{# redirects’}} new address from a full URL to a path on this site?', ['count' => $count]),
            RedirectIssue::TEMPORARY => Craft::t('livehand-seo', 'Make {count, plural, =1{1 temporary redirect} other{# temporary redirects}} permanent (301)?', ['count' => $count]),
            default => Craft::t('livehand-seo', 'Fix all {count, plural, =1{1 redirect} other{# redirects}} with “{label}”?', ['count' => $count, 'label' => self::label($code)]),
        };
    }

    /** @param array{fix: string|null, fixDestination: string|null, example?: string|null} $issue */
    public static function fixLabel(array $issue): ?string
    {
        return match ($issue['fix']) {
            RedirectIssue::FIX_DESTINATION => Craft::t('livehand-seo', 'Point to {destination}', ['destination' => self::shortDestination((string)$issue['fixDestination'])]),
            RedirectIssue::FIX_PERMANENT => Craft::t('livehand-seo', 'Make permanent'),
            RedirectIssue::FIX_DELETE => Craft::t('livehand-seo', 'Delete it'),
            default => null,
        };
    }

    // Running ----------------------------------------------------------------

    /** @return array{checkedAt: int, checked: int, issues: array<int, list<array{code: string, severity: string, fix: string|null, fixDestination: string|null, example?: string|null}>>} */
    private function run(): array
    {
        $this->answered = [];
        $this->rules = [];
        /** @var list<array<string, mixed>> $rows */
        // Patterns are checked too, and exact redirects can lead through them.
        $rows = (new Query())
            ->from(Table::REDIRECTS)
            ->where(['enabled' => true])
            ->orderBy(['id' => SORT_ASC])
            ->all();
        $store = new RedirectSnapshot($rows, Redirects::fromRow(...));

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
     * route, a public template, a file in the web root, or a Craft
     * trigger (actions, the control panel). When in doubt, it does: a
     * false "leads nowhere" is worse than a missed one. Also used by the
     * SEO checks, for canonical URLs.
     */
    public function answers(string $path, ?string $siteId): bool
    {
        $site = $siteId !== null ? Craft::$app->getSites()->getSiteById((int)$siteId) : Craft::$app->getSites()->getPrimarySite();
        if ($site === null) {
            return true;
        }
        $path = RedirectPath::normalize($path);
        $key = $site->id . '|' . $path;

        return $this->answered[$key] ??= $this->computeAnswers($path, $site);
    }

    private function computeAnswers(string $path, Site $site): bool
    {
        try {
            $general = Craft::$app->getConfig()->getGeneral();
            $firstSegment = explode('/', $path)[0];
            if (in_array($firstSegment, array_filter([$general->actionTrigger, $general->cpTrigger]), true)) {
                return true;
            }
            if ($this->isFile($path, $site)) {
                return true;
            }
            // Craft's config/redirects.php sends it on.
            if (CraftRedirectRules::matchPath($path, $site) !== null) {
                return true;
            }
            foreach ($this->siteRules($site) as $regex) {
                if (preg_match($regex, $path) === 1) {
                    return true;
                }
            }

            return !$general->headlessMode && $this->isTemplate($path, $site);
        } catch (Throwable $e) {
            Craft::warning("Couldn’t check whether /{$path} is served: " . $e->getMessage(), __METHOD__);

            return true;
        }
    }

    /** A file in the web root, under the site's base path. */
    private function isFile(string $path, Site $site): bool
    {
        $webroot = Craft::getAlias('@webroot', false);
        if (!is_string($webroot) || $path === '' || str_contains($path, '..')) {
            return false;
        }
        $basePath = trim((string)parse_url((string)$site->getBaseUrl(), PHP_URL_PATH), '/');
        $file = rtrim($webroot, '/') . '/' . ($basePath !== '' ? $basePath . '/' : '') . $path;

        // Paths are lowercased when normalized; files on a case-sensitive disk may not be.
        return is_file($file) || is_file(rtrim($file, '/') . '/index.html') || $this->isFileIgnoringCase($file);
    }

    private function isFileIgnoringCase(string $file): bool
    {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            return false;
        }
        $name = mb_strtolower(basename($file));
        foreach (scandir($dir) ?: [] as $entry) {
            if (mb_strtolower($entry) === $name && is_file("$dir/$entry")) {
                return true;
            }
        }

        return false;
    }

    /**
     * The site's URL rules as regexes: config/routes.php, the routes made
     * in Settings → Routes, and rules plugins register (sitemaps, robots.txt).
     *
     * @return list<string>
     */
    private function siteRules(Site $site): array
    {
        if (isset($this->rules[(int)$site->id])) {
            return $this->rules[(int)$site->id];
        }
        $rules = $this->withSite($site, static function() use ($site): array {
            $rules = Craft::$app->getRoutes()->getConfigFileRoutes();
            foreach (Craft::$app->getProjectConfig()->get(ProjectConfig::PATH_ROUTES) ?? [] as $route) {
                if (is_array($route) && isset($route['uriPattern']) && (empty($route['siteUid']) || $route['siteUid'] === $site->uid)) {
                    $rules[] = ['pattern' => (string)$route['uriPattern'], 'template' => (string)($route['template'] ?? '')];
                }
            }
            // Plugins (this one included) often register their site rules only on
            // front-end requests, so this plugin's own are added directly.
            $rules = array_merge($rules, Plugin::getInstance()->siteUrlRules((int)$site->id));
            $event = new RegisterUrlRulesEvent(['rules' => $rules]);
            Event::trigger(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, $event);

            return $event->rules;
        });

        $regexes = [];
        foreach ($rules as $pattern => $route) {
            $config = is_array($route) && isset($route['pattern'])
                ? $route
                : ['pattern' => (string)$pattern, 'route' => is_string($route) ? $route : 'x'];
            if (!isset($config['route']) && !isset($config['template'])) {
                $config['route'] = 'x';
            }
            try {
                $rule = new UrlRule($config);
                // A rule tied to a host can't be checked from a path alone; it doesn't count here.
                if ($rule->host === null && is_string($rule->pattern)) {
                    $regexes[] = $rule->pattern . 'i';
                }
            } catch (Throwable) {
                // A rule Yii can't build doesn't route anything either.
            }
        }

        return $this->rules[(int)$site->id] = $regexes;
    }

    private function isTemplate(string $path, Site $site): bool
    {
        if ($path === '') {
            return false;
        }

        return $this->withSite($site, static fn(): bool => Craft::$app->getView()->doesTemplateExist($path, View::TEMPLATE_MODE_SITE, true));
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
        $sites = Craft::$app->getSites();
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

    /** @param array<string, mixed> $row */
    private static function usage(array $row): ?RedirectUsage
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
        );
    }

    /**
     * The site's base URL, to spot full URLs to the site itself. A redirect
     * for every site only gets one when there is a single site: a full URL
     * from one site to another is deliberate.
     */
    private function baseUrl(?int $siteId): ?string
    {
        $sites = Craft::$app->getSites();
        if ($siteId === null) {
            $all = $sites->getAllSites();
            $site = count($all) === 1 ? $all[0] : null;
        } else {
            $site = $sites->getSiteById($siteId);
        }
        $url = $site?->getBaseUrl();

        return $url !== null && RedirectPath::isAbsolute($url) ? $url : null;
    }

    /** A full URL to the redirect's own site becomes a site path, as saved by hand. */
    private function siteRelative(string $destination, ?int $siteId): string
    {
        $base = $this->baseUrl($siteId);
        if ($base !== null && RedirectPath::isAbsolute($destination)) {
            $relative = RedirectUrl::relativeTo($destination, $base);
            if ($relative !== null) {
                return $relative;
            }
        }

        return $destination;
    }

    private static function shortDestination(string $destination): string
    {
        $destination = RedirectPath::isAbsolute($destination) ? $destination : '/' . ltrim($destination, '/');

        return StringHelper::truncate($destination, 60);
    }

    private static function date(mixed $value): ?DateTime
    {
        return is_string($value) && $value !== '' ? new DateTime($value, new DateTimeZone('UTC')) : null;
    }
}
