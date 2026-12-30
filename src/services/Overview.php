<?php

namespace livehand\seo\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use DateTime;
use livehand\seo\db\Table;
use livehand\seo\engine\Checks\Catalog;
use livehand\seo\engine\Checks\Severity;
use livehand\seo\Feature;
use livehand\seo\helpers\FindingText;
use livehand\seo\helpers\SearchAccess;
use livehand\seo\Plugin;
use yii\base\Component as YiiComponent;
use yii\queue\ExecEvent;

/**
 * LiveHand → Overview and the "SEO overview" dashboard widget: one card per
 * area the user may see, each with a status, a headline and a link to the
 * screen it summarizes. Everything comes from data the plugin already keeps
 * on the site; nothing here calls out.
 *
 * Cards are cached per user for a few minutes: the widget is drawn on every
 * dashboard visit, and some sources (redirect checks, crawler totals) cost
 * queries.
 */
class Overview extends Component
{
    public const STATUS_OK = 'ok';
    /** Nothing's wrong, but something could be better. */
    public const STATUS_BETTER = 'better';
    public const STATUS_PROBLEM = 'problem';
    public const STATUS_BROKEN = 'broken';
    /** Nothing to judge yet (a check that hasn't run, a card that only informs). */
    public const STATUS_INFO = 'info';

    /** How far back "this week" looks. */
    public const DAYS = 7;

    private const CACHE_KEY = 'livehand-seo:overview:';
    private const CACHE_SECONDS = 300;
    /** Our background jobs that failed for good, newest first (see recordJobFailure()). */
    private const FAILURES_KEY = 'livehand-seo:job-failures';
    private const FAILURES_KEPT = 20;

    /**
     * The cards this user may see, in order.
     *
     * @return list<array{key: string, title: string, status: string, headline: string, lines: list<array{text: string, url?: string|null}>, link: array{label: string, url: string}|null}>
     */
    public function cards(?User $user = null, bool $fresh = false): array
    {
        $user ??= Craft::$app->getUser()->getIdentity();
        if ($user === null) {
            return [];
        }
        // Always as it is now: a site that's just been opened to search
        // engines (or closed) mustn't show the cached cards from before.
        $access = SearchAccess::note();
        $key = self::CACHE_KEY . $user->id . ':' . Craft::$app->language . ':' . ($access['status'] ?? 'open');
        if (!$fresh) {
            $cached = Craft::$app->getCache()->get($key);
            if (is_array($cached)) {
                /** @var list<array{key: string, title: string, status: string, headline: string, lines: list<array{text: string, url?: string|null}>, link: array{label: string, url: string}|null}> $cached */
                return $cached;
            }
        }

        $cards = array_values(array_filter([
            $this->setupCard($user),
            $this->doctorCard($user),
            $this->issuesCard($user),
            $this->redirectsCard($user),
            $this->crawlersCard($user),
            $this->sitemapsCard($user, $access),
            $this->pluginCard($user),
        ]));
        Craft::$app->getCache()->set($key, $cards, self::CACHE_SECONDS);

        return $cards;
    }

    /**
     * The headline over all cards: how many need attention.
     *
     * @param list<array{status: string}> $cards
     * @param array{status: string}|null $access what keeps search engines away, shown above it (SearchAccess::note())
     * @return array{status: string, text: string}
     */
    public static function summary(array $cards, ?array $access = null): array
    {
        $count = static fn(string $status): int => count(array_filter($cards, static fn(array $card): bool => $card['status'] === $status));
        $broken = $count(self::STATUS_BROKEN);
        $attention = $broken + $count(self::STATUS_PROBLEM);
        if ($attention === 0) {
            return [
                'status' => ($access['status'] ?? null) === self::STATUS_BROKEN ? self::STATUS_BROKEN : self::STATUS_OK,
                'text' => match (true) {
                    $access !== null => Craft::t('livehand-seo', 'Nothing else needs your attention.'),
                    $count(self::STATUS_BETTER) > 0 => Craft::t('livehand-seo', 'Nothing needs your attention, but some things could be better.'),
                    default => Craft::t('livehand-seo', 'All good: nothing needs your attention.'),
                },
            ];
        }

        return [
            'status' => $broken > 0 ? self::STATUS_BROKEN : self::STATUS_PROBLEM,
            'text' => Craft::t('livehand-seo', '{count, plural, =1{1 area needs your attention.} other{# areas need your attention.}}', ['count' => $attention]),
        ];
    }

    /** Whether this user sees anything on the overview (it's in the nav only then). */
    public static function canView(User $user): bool
    {
        // Only the permissions some card is for: settings or bulk editing alone would see nothing.
        foreach ([Plugin::PERMISSION_ISSUES, Plugin::PERMISSION_REDIRECTS, Plugin::PERMISSION_TRAFFIC, Plugin::PERMISSION_DEFAULTS] as $permission) {
            if ($user->can($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Queue listener: remembers our own jobs that failed for good, so the
     * overview can say so. Craft's queue screen keeps the details.
     */
    public static function recordJobFailure(ExecEvent $event): void
    {
        if ($event->retry || !is_object($event->job) || !str_starts_with($event->job::class, 'livehand\\seo\\')) {
            return;
        }
        $cache = Craft::$app->getCache();
        $failures = $cache->get(self::FAILURES_KEY);
        $failures = is_array($failures) ? $failures : [];
        $description = method_exists($event->job, 'getDescription') ? (string)$event->job->getDescription() : $event->job::class;
        array_unshift($failures, [
            'at' => time(),
            'job' => $description,
            'error' => mb_substr((string)$event->error?->getMessage(), 0, 200),
        ]);
        $cache->set(self::FAILURES_KEY, array_slice($failures, 0, self::FAILURES_KEPT), self::DAYS * 86400);
    }

    /**
     * Our jobs that failed in the last week.
     *
     * @return list<array{at: int, job: string, error: string}>
     */
    public function recentFailures(): array
    {
        $failures = Craft::$app->getCache()->get(self::FAILURES_KEY);
        if (!is_array($failures)) {
            return [];
        }
        $since = time() - self::DAYS * 86400;

        /** @var list<array{at: int, job: string, error: string}> */
        return array_values(array_filter($failures, static fn($failure): bool => is_array($failure) && ($failure['at'] ?? 0) >= $since));
    }

    /** Forgets cached cards (after a failure is cleared, in tests). */
    public function forgetFailures(): void
    {
        Craft::$app->getCache()->delete(self::FAILURES_KEY);
    }

    // Cards ---------------------------------------------------------------

    /** @return array<string, mixed>|null */
    private function setupCard(User $user): ?array
    {
        $plugin = Plugin::getInstance();
        if (!$plugin->hasFeature(Feature::SetupWizard) || !$plugin->getSetup()->shouldOffer($user)) {
            return null;
        }
        $left = array_filter($plugin->getSetup()->steps($user), static fn(array $step): bool => !$step['done'] && !$step['optional']);
        if ($left === []) {
            return null;
        }

        return self::card('setup', Craft::t('livehand-seo', 'Set up'), self::STATUS_PROBLEM,
            Craft::t('livehand-seo', '{count, plural, =1{1 setup step is left.} other{# setup steps are left.}}', ['count' => count($left)]),
            [], Craft::t('livehand-seo', 'Continue setup'), 'livehand/seo/setup');
    }

    /** @return array<string, mixed>|null */
    private function doctorCard(User $user): ?array
    {
        $plugin = Plugin::getInstance();
        if (!$user->can(Plugin::PERMISSION_ISSUES) || !$plugin->hasFeature(Feature::Doctor)) {
            return null;
        }
        $summary = $plugin->getDoctor()->summary();
        $title = Craft::t('livehand-seo', 'Live site check');
        if ($summary === null) {
            return self::card('doctor', $title, self::STATUS_INFO,
                Craft::t('livehand-seo', 'The Doctor hasn’t checked this copy of the site yet.'),
                [], Craft::t('livehand-seo', 'Open the Doctor'), 'livehand/seo/doctor');
        }
        $status = $summary['broken'] > 0 ? self::STATUS_BROKEN : ($summary['problem'] > 0 ? self::STATUS_PROBLEM : self::STATUS_OK);
        $lines = [];
        $finished = $summary['dateFinished'] !== '' ? strtotime($summary['dateFinished']) : false;
        if ($finished !== false) {
            $lines[] = ['text' => Craft::t('livehand-seo', 'Last checked {date}.', ['date' => Craft::$app->getFormatter()->asRelativeTime($finished)])];
        }

        return self::card('doctor', $title, $status,
            Craft::t('livehand-seo', '{broken} broken, {problem} with problems, {ok} OK.', ['broken' => $summary['broken'], 'problem' => $summary['problem'], 'ok' => $summary['ok']]),
            $lines, Craft::t('livehand-seo', 'Open the Doctor'), 'livehand/seo/doctor');
    }

    /** @return array<string, mixed>|null */
    private function issuesCard(User $user): ?array
    {
        $plugin = Plugin::getInstance();
        if (!$user->can(Plugin::PERMISSION_ISSUES) || !$plugin->hasFeature(Feature::LocalChecks)) {
            return null;
        }
        $siteId = self::siteScope($user);
        if ($siteId === false) {
            return null;
        }
        $findings = $plugin->getFindings();
        $counts = $findings->counts($siteId);
        $title = Craft::t('livehand-seo', 'Page issues');
        $checked = $findings->checkedCount($siteId);
        // What the identity lacks is on every page, and fixed in one place.
        $canAdd = $user->can(Plugin::PERMISSION_DEFAULTS);
        $lines = array_map(static fn(array $gap): array => ['text' => $gap['text'], 'url' => $canAdd ? $gap['url'] : null], $plugin->getIdentity()->gaps($siteId));
        if ($checked === 0) {
            return self::card('issues', $title, $lines !== [] ? self::STATUS_PROBLEM : self::STATUS_INFO,
                Craft::t('livehand-seo', 'No pages have been checked yet.'), $lines, Craft::t('livehand-seo', 'Open SEO issues'), 'livehand/seo/issues');
        }

        $bySeverity = [];
        foreach ($counts as $id => $count) {
            $severity = isset(Catalog::all()[$id]) ? Catalog::get($id)['severity'] : Severity::Info;
            $bySeverity[$severity->value] = ($bySeverity[$severity->value] ?? 0) + 1;
        }
        $critical = $bySeverity[Severity::Critical->value] ?? 0;
        $warnings = $bySeverity[Severity::Warning->value] ?? 0;
        $status = match (true) {
            $critical > 0 => self::STATUS_BROKEN,
            $warnings > 0, $lines !== [] => self::STATUS_PROBLEM,
            $counts !== [] => self::STATUS_BETTER,
            default => self::STATUS_OK,
        };
        $headline = $counts === []
            ? Craft::t('livehand-seo', 'Nothing to fix on the {count, number} pages checked.', ['count' => $checked])
            : Craft::t('livehand-seo', 'Kinds of issue found on the {count, number} pages checked: {critical, number} critical, {warnings, number} {warnings, plural, =1{warning} other{warnings}}, {others, number} {others, plural, =1{suggestion} other{suggestions}}.', ['critical' => $critical, 'warnings' => $warnings, 'others' => count($counts) - $critical - $warnings, 'count' => $checked]);

        foreach (array_slice($counts, 0, 3, true) as $id => $count) {
            $lines[] = [
                'text' => Craft::t('livehand-seo', '{issue}: {count, plural, =1{1 page} other{# pages}}', ['issue' => FindingText::label($id), 'count' => $count]),
                'url' => UrlHelper::cpUrl('livehand/seo/issues', ['check' => $id]),
            ];
        }

        return self::card('issues', $title, $status, $headline, $lines, Craft::t('livehand-seo', 'Open SEO issues'), 'livehand/seo/issues');
    }

    /** @return array<string, mixed>|null */
    private function redirectsCard(User $user): ?array
    {
        $plugin = Plugin::getInstance();
        if (!$user->can(Plugin::PERMISSION_REDIRECTS) || !$plugin->hasFeature(Feature::Redirects)) {
            return null;
        }
        $since = Db::prepareDateForDb(new DateTime('-' . self::DAYS . ' days'));
        $status = self::STATUS_OK;
        $lines = [];

        $total = (int)(new Query())->from(Table::REDIRECTS)->where(['enabled' => true])->count();
        $used = (int)(new Query())->from(Table::REDIRECTS)->where(['enabled' => true])->andWhere(['>=', 'lastHitAt', $since])->count();
        $headline = $total === 0
            ? Craft::t('livehand-seo', 'No redirects yet.')
            : Craft::t('livehand-seo', '{used, number} of {total, plural, =1{1 redirect} other{# redirects}} used this week.', ['used' => $used, 'total' => $total]);

        $checks = $plugin->getRedirectChecks();
        if ($checks->isChecking() && $total > 0) {
            $issues = $checks->report()['issues'];
            $liveErrors = count(RedirectChecks::idsWith(['issues' => $issues], RedirectChecks::LIVE_ERROR));
            if ($liveErrors > 0) {
                $lines[] = [
                    'text' => Craft::t('livehand-seo', '{count, plural, =1{1 redirect ends} other{# redirects end}} in an error when followed.', ['count' => $liveErrors]),
                    'url' => UrlHelper::cpUrl('livehand/seo/redirects'),
                ];
            }
            if ($issues !== []) {
                $serious = count(array_filter($issues, static fn(array $list): bool => in_array(Severity::Critical->value, array_column($list, 'severity'), true)));
                $status = $serious > 0 ? self::STATUS_BROKEN : self::STATUS_PROBLEM;
                $lines[] = [
                    'text' => Craft::t('livehand-seo', '{count, plural, =1{1 redirect needs attention.} other{# redirects need attention.}}', ['count' => count($issues)]),
                    'url' => UrlHelper::cpUrl('livehand/seo/redirects'),
                ];
            }
        }

        if ($plugin->getNotFoundLog()->isLogging()) {
            $recent = (new Query())
                ->select(['uri', 'hitCount', 'siteId'])
                ->from(Table::NOT_FOUND)
                ->where(['ignored' => false])
                ->andWhere(['>=', 'lastSeenAt', $since])
                ->orderBy(['hitCount' => SORT_DESC, 'id' => SORT_DESC]);
            $count = (int)(clone $recent)->count();
            $lines[] = [
                'text' => Craft::t('livehand-seo', '{count, plural, =0{No addresses returned “not found” this week.} =1{1 address returned “not found” this week.} other{# addresses returned “not found” this week.}}', ['count' => $count]),
                'url' => $count > 0 ? UrlHelper::cpUrl('livehand/seo/404s') : null,
            ];
            foreach ($recent->limit(3)->all() as $row) {
                $lines[] = ['text' => '/' . ltrim((string)$row['uri'], '/') . ' · ' . Craft::t('livehand-seo', '{count, plural, =1{1 request} other{# requests}} since first seen', ['count' => (int)$row['hitCount']])];
            }
        }

        return self::card('redirects', Craft::t('livehand-seo', 'Redirects and 404s'), $status, $headline, $lines, Craft::t('livehand-seo', 'Open redirects'), 'livehand/seo/redirects');
    }

    /** @return array<string, mixed>|null */
    private function crawlersCard(User $user): ?array
    {
        $plugin = Plugin::getInstance();
        if (!$user->can(Plugin::PERMISSION_TRAFFIC) || !$plugin->hasFeature(Feature::BotAnalytics) || !$plugin->getAiTraffic()->isCounting()) {
            return null;
        }
        $report = $plugin->getAiTraffic()->report(null, self::DAYS);
        $totals = $report['totals'];
        $errors = 0;
        foreach ($report['bots'] as $list) {
            foreach ($list as $bot) {
                $errors += (int)($bot['errors'] ?? 0);
            }
        }
        $lines = [
            ['text' => Craft::t('livehand-seo', 'AI crawlers: {count, plural, =1{1 visit} other{# visits}}', ['count' => $totals['ai'] ?? 0])],
        ];
        if (($totals['fake'] ?? 0) > 0) {
            $lines[] = ['text' => Craft::t('livehand-seo', 'Fake crawlers caught: {count, plural, =1{1 visit} other{# visits}}', ['count' => $totals['fake']])];
        }
        if (($totals['referrals'] ?? 0) > 0) {
            $lines[] = ['text' => Craft::t('livehand-seo', 'Visitors sent by AI assistants: {count, number}', ['count' => $totals['referrals']])];
        }
        if ($errors > 0) {
            $lines[] = ['text' => Craft::t('livehand-seo', 'Crawler visits that got an error or “not found”: {count, number}', ['count' => $errors])];
        }

        // Crawlers asking for missing pages is normal; the 404 and Doctor cards flag what to fix.
        // No visits at all is neither good nor bad: a new site, or one nobody links to yet.
        return self::card('crawlers', Craft::t('livehand-seo', 'Crawlers'), array_sum($totals) > 0 ? self::STATUS_OK : self::STATUS_INFO,
            Craft::t('livehand-seo', 'Search engines visited {count, plural, =1{once} other{# times}} this week.', ['count' => $totals['search'] ?? 0]),
            $lines, Craft::t('livehand-seo', 'Open AI traffic'), 'livehand/seo/ai-traffic');
    }

    /**
     * @param array{status: string, headline: string}|null $access what keeps search engines away (SearchAccess::note())
     * @return array<string, mixed>|null
     */
    private function sitemapsCard(User $user, ?array $access): ?array
    {
        $plugin = Plugin::getInstance();
        if (!$user->can(Plugin::PERMISSION_DEFAULTS) || !$plugin->hasFeature(Feature::Sitemaps) || !$plugin->getSettings()->sitemapsEnabled) {
            return null;
        }
        $listed = (int)(new Query())->from(Table::SITEMAP_ROWS)->where($plugin->getSitemaps()->liveCondition())->count();
        $hidden = (int)(new Query())->from(Table::DOCUMENTS)->where(['indexable' => false])->count();
        $status = $access['status'] ?? self::STATUS_OK;
        $lines = [
            ['text' => $access['headline'] ?? Craft::t('livehand-seo', 'Nothing here blocks search engines.')],
            ['text' => Craft::t('livehand-seo', 'Kept out of search on purpose: {count, plural, =1{1 page} other{# pages}}', ['count' => $hidden])],
        ];
        if ($plugin->hasFeature(Feature::IndexNow) && $plugin->getIndexNow()->isActive()) {
            $last = $plugin->getIndexNow()->recent(1)[0] ?? null;
            if ($last !== null) {
                if (!$last['ok'] && $status !== self::STATUS_BROKEN) {
                    $status = self::STATUS_PROBLEM;
                }
                $lines[] = ['text' => $last['ok']
                    ? Craft::t('livehand-seo', 'Search engines last told about changes {date}.', ['date' => Craft::$app->getFormatter()->asRelativeTime($last['dateCreated'])])
                    : Craft::t('livehand-seo', 'The last IndexNow submission failed: {message}', ['message' => $last['message']])];
            }
        }

        return self::card('sitemaps', Craft::t('livehand-seo', 'Sitemaps and indexing'), $status,
            Craft::t('livehand-seo', '{count, plural, =1{1 page} other{# pages}} listed in sitemaps.', ['count' => $listed]),
            $lines, Craft::t('livehand-seo', 'Open sitemaps'), 'livehand/seo/sitemaps');
    }

    /** @return array<string, mixed>|null */
    private function pluginCard(User $user): ?array
    {
        if (!$user->admin && !$user->can('utility:updates')) {
            return null;
        }
        $plugin = Plugin::getInstance();
        $status = self::STATUS_OK;
        $lines = [];
        $headline = Craft::t('livehand-seo', 'Version {version}.', ['version' => $plugin->getVersion()]);
        $link = null;

        // Only what Craft already fetched: never a request from this screen.
        $updates = Craft::$app->getUpdates();
        if ($updates->getIsUpdateInfoCached()) {
            $update = $updates->getUpdates()->plugins[$plugin->handle] ?? null;
            if ($update !== null && $update->getHasReleases()) {
                $status = self::STATUS_PROBLEM;
                $latest = $update->getLatest();
                $headline = Craft::t('livehand-seo', 'Version {version}. {latest} is available.', ['version' => $plugin->getVersion(), 'latest' => $latest?->version ?? '']);
                $link = 'utilities/updates';
            } else {
                $headline = Craft::t('livehand-seo', 'Version {version}, up to date.', ['version' => $plugin->getVersion()]);
            }
        }

        $failures = $this->recentFailures();
        if ($failures !== []) {
            $status = self::STATUS_PROBLEM;
            $lines[] = ['text' => Craft::t('livehand-seo', '{count, plural, =1{1 background job failed this week} other{# background jobs failed this week}}, most recently: {job}', ['count' => count($failures), 'job' => $failures[0]['job']]), 'url' => UrlHelper::cpUrl('utilities/queue-manager')];
        }

        return self::card('plugin', $plugin->productName(), $status, $headline, $lines,
            $link !== null ? Craft::t('livehand-seo', 'See updates') : null, $link);
    }

    // Helpers -------------------------------------------------------------

    /**
     * @param list<array{text: string, url?: string|null}> $lines
     * @return array{key: string, title: string, status: string, headline: string, lines: list<array{text: string, url?: string|null}>, link: array{label: string, url: string}|null}
     */
    private static function card(string $key, string $title, string $status, string $headline, array $lines, ?string $linkLabel, ?string $linkPath): array
    {
        return [
            'key' => $key,
            'title' => $title,
            'status' => $status,
            'headline' => $headline,
            'lines' => $lines,
            'link' => $linkLabel !== null && $linkPath !== null ? ['label' => $linkLabel, 'url' => UrlHelper::cpUrl($linkPath)] : null,
        ];
    }

    /**
     * Which site the issue counts cover: all sites (null) when the user may
     * edit all of them, else the first they may edit; false if none.
     */
    private static function siteScope(User $user): int|null|false
    {
        $sites = Craft::$app->getSites();
        $editable = $sites->getEditableSites();
        if (count($editable) === count($sites->getAllSites())) {
            return null;
        }

        return $editable[0]->id ?? false;
    }
}
