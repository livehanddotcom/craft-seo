<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Feature;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Queue\Enums\JobStatus;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Queue\Models\JobProgress as TrackedJob;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Models\User;
use CraftCms\Cms\Utility\Utilities;
use CraftCms\Cms\Utility\Utilities\QueueManager;
use CraftCms\Cms\Utility\Utilities\Updates as UpdatesUtility;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LiveHand\Seo\Engine\Checks\Catalog;
use LiveHand\Seo\Engine\Checks\Severity;
use LiveHand\Seo\Engine\Crawl\CrawlerSilence;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\PageList;
use LiveHand\Seo\Publishing\Pages;
use LiveHand\Seo\Publishing\TemplatePage;
use LiveHand\Seo\Redirects\RedirectChecks;

/**
 * LiveHand → Overview and the "SEO overview" dashboard widget: the one thing to do next,
 * and one card per area the person may see, each with a status, a headline and a link to
 * the screen it summarizes. Everything comes from data the plugin already keeps on the
 * site; nothing here calls out.
 */
final class Overview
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

    /**
     * What can be the next step, the most pressing first: what's wrong, then what would
     * help. Info findings aren't here: a page that's hidden from search engines usually is
     * so on purpose.
     */
    private const NEXT = [
        'broken', 'setup', 'identity', 'critical', 'warning', 'redirects', 'problem', 'jobs', 'indexnow', 'update',
        'get-found', 'pages', 'suggestion',
    ];

    private const FAILURES_KEY = 'livehand-seo:job-failures';

    /** @var list<array{kind: string, headline: string, text: ?string, link: array{label: string, url: string}|null}> What there is to do, while the cards are made */
    private array $steps = [];

    /** @param array{status: string, headline: string}|null $access what keeps search engines away (SearchAccess::note()) */
    public function cards(?array $access): array
    {
        return $this->state($access)['cards'];
    }

    /**
     * All the overview shows this person: the cards, the one thing to do next, and the
     * "Get found" lists, if they may mark them (see GetFound).
     *
     * There's no next step when there's nothing to do, and while the site's own settings
     * keep search engines away: the note that says so is the next step then. A step
     * without a link is one they can't do themselves; it's only next when there's nothing
     * they can.
     *
     * @param array{status: string, headline: string}|null $access what keeps search engines away (SearchAccess::note())
     * @return array{
     *     cards: list<array{key: string, title: string, status: string, headline: string, lines: list<array{text: string, url?: string|null}>, link: array{label: string, url: string}|null}>,
     *     next: array{kind: string, headline: string, text: ?string, link: array{label: string, url: string}|null}|null,
     *     getFound: list<array{host: string, sitemaps: list<string>, steps: array<string, array{name: string, text: string, link: string, url: string, help: string, isDone: bool}>}>,
     * }
     */
    public function state(?array $access): array
    {
        $user = \Illuminate\Support\Facades\Auth::user();
        if (!$user instanceof User || !Plugin::canViewOverview()) {
            return ['cards' => [], 'next' => null, 'getFound' => []];
        }
        $this->steps = [];
        $newPages = self::newPages($user);
        $cards = array_values(array_filter([
            $this->setupCard($user),
            $this->doctorCard($user),
            $this->issuesCard($user, $newPages),
            $this->redirectsCard($user),
            $this->crawlersCard($user),
            $this->sitemapsCard($user, $access),
            $this->pluginCard($user),
        ]));
        $getFound = $user->can(Plugin::PERMISSION_DEFAULTS) ? array_values(app(GetFound::class)->lists()) : [];
        $this->addGetFoundStep($getFound);
        if ($newPages) {
            $this->addStep(
                'pages',
                Text::t('{count, plural, =1{1 new page has no entry.} other{# new pages have no entry.}}', ['count' => $newPages['count']]),
                Text::t('Add those that people should find in search, with a title and description. Ignore the others.'),
                Text::t('See the new pages'),
                $newPages['path'],
            );
        }
        usort($this->steps, static fn (array $a, array $b): int => self::rank($a) <=> self::rank($b));

        return [
            'cards' => $cards,
            'next' => ($access['status'] ?? null) !== self::STATUS_BROKEN ? $this->steps[0] ?? null : null,
            'getFound' => $getFound,
        ];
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
        $count = static fn (string $status): int => count(array_filter($cards, static fn (array $card): bool => $card['status'] === $status));
        $broken = $count(self::STATUS_BROKEN);
        $attention = $broken + $count(self::STATUS_PROBLEM);
        if ($attention === 0) {
            return [
                'status' => ($access['status'] ?? null) === self::STATUS_BROKEN ? self::STATUS_BROKEN : self::STATUS_OK,
                'text' => match (true) {
                    $access !== null => Text::t('Nothing else needs your attention.'),
                    $count(self::STATUS_BETTER) > 0 => Text::t('Nothing needs your attention, but some things could be better.'),
                    default => Text::t('All good: nothing needs your attention.'),
                },
            ];
        }

        return [
            'status' => $broken > 0 ? self::STATUS_BROKEN : self::STATUS_PROBLEM,
            'text' => Text::t('{count, plural, =1{1 area needs your attention.} other{# areas need your attention.}}', ['count' => $attention]),
        ];
    }

    public function handle(JobFailed $event): void
    {
        $job = $event->job->resolveName();
        if (str_starts_with($job, 'LiveHand\\Seo\\')) {
            $id = (string)$event->job->uuid();
            // One which Craft doesn't track can't be asked about later.
            $id = $id !== '' && app(JobProgress::class)->exists($id) ? $id : '';
            // One which was retried and failed again counts once.
            $recent = array_filter($this->recentFailures(), static fn (array $row) => $id === '' || ($row['id'] ?? '') !== $id);
            array_unshift($recent, ['job' => class_basename($job), 'at' => time(), 'id' => $id]);
            Cache::put(self::FAILURES_KEY, array_slice($recent, 0, 20), now()->addDays(self::DAYS));
        }
    }

    /**
     * Our jobs which failed in the last week, and still have to be retried.
     *
     * @return list<array{job: string, at: int, id?: string}>
     */
    private function recentFailures(): array
    {
        $recent = array_filter(Cache::get(self::FAILURES_KEY, []), static fn (array $row) => $row['at'] >= time() - self::DAYS * 86400);
        $ids = array_filter(array_column($recent, 'id'));
        $failed = $ids ? TrackedJob::query()->whereIn('uid', $ids)->where('status', JobStatus::Failed)->pluck('uid')->all() : [];

        return array_values(array_filter($recent, static fn (array $row) => in_array($row['id'] ?? '', ['', ...$failed], true)));
    }

    // The next step --------------------------------------------------------

    /**
     * Something this person could do next.
     *
     * @param string $kind one of NEXT
     * @param ?string $path null when they can't do it themselves; $text then says who can
     */
    private function addStep(string $kind, string $headline, ?string $text, string $label, ?string $path): void
    {
        $this->steps[] = [
            'kind' => $kind,
            'headline' => $headline,
            'text' => $text,
            'link' => $path !== null ? ['label' => $label, 'url' => Url::cpUrl($path)] : null,
        ];
    }

    /**
     * @param array{kind: string, link: array{label: string, url: string}|null} $step
     * @return array{bool, int}
     */
    private static function rank(array $step): array
    {
        return [$step['link'] === null, (int)array_search($step['kind'], self::NEXT, true)];
    }

    /**
     * What only the site's owner can do, in the order of the list.
     *
     * @param list<array{host: string, steps: array<string, array{name: string, text: string, isDone: bool, ...}>, ...}> $lists GetFound::lists()
     */
    private function addGetFoundStep(array $lists): void
    {
        foreach ($lists as $list) {
            $step = array_find($list['steps'], static fn (array $step): bool => !$step['isDone']);
            if ($step !== null) {
                $this->addStep(
                    'get-found',
                    Text::t('Get found: {name}', ['name' => count($lists) > 1 ? "{$step['name']} ({$list['host']})" : $step['name']]),
                    $step['text'],
                    Text::t('Go to the list'),
                    'livehand/seo/overview#get-found',
                );

                return;
            }
        }
    }

    /**
     * The pages without an entry which wait for this person to say whether they belong in search
     * (see PageList): how many, and where they're listed. Who may not edit all sites sees those
     * of one at a time.
     *
     * @return ?array{count: int, path: string} Null when there are none
     */
    private static function newPages(User $user): ?array
    {
        if (!$user->can(Plugin::PERMISSION_PAGES) || !Feature::TemplatePages->enabled()) {
            return null;
        }
        $sites = app(Sites::class);
        $editable = $sites->getEditableSites();
        $counts = PageList::newBySite($editable->pluck('id')->all());
        $first = $editable->first(static fn (Site $site) => isset($counts[$site->id]));
        $path = 'livehand/seo/pages?view=new';

        return match (true) {
            $first === null => null,
            count($editable) === count($sites->getAllSites()) => ['count' => array_sum($counts), 'path' => $path],
            default => ['count' => $counts[$first->id], 'path' => "$path&forSite=$first->handle"],
        };
    }

    // Cards ---------------------------------------------------------------

    private function doctorCard(User $user): ?array
    {
        $plugin = Plugin::getInstance();
        if (!$user->can(Plugin::PERMISSION_ISSUES) || !$plugin->hasFeature(Feature::Doctor)) {
            return null;
        }
        $summary = app(\LiveHand\Seo\Background\Doctor::class)->summary();
        $title = Text::t('Live site check');
        if ($summary === null) {
            return self::card('doctor', $title, self::STATUS_INFO,
                Text::t('The Doctor hasn’t checked this copy of the site yet.'),
                [], Text::t('Open the Doctor'), 'livehand/seo/doctor');
        }
        $status = $summary['broken'] > 0 ? self::STATUS_BROKEN : ($summary['problem'] > 0 ? self::STATUS_PROBLEM : self::STATUS_OK);
        if ($status !== self::STATUS_OK) {
            $this->addStep(
                $status,
                $summary['broken'] > 0
                    ? Text::t('{count, plural, =1{1 address on the live site is broken.} other{# addresses on the live site are broken.}}', ['count' => $summary['broken']])
                    : Text::t('{count, plural, =1{1 address on the live site has a problem.} other{# addresses on the live site have a problem.}}', ['count' => $summary['problem']]),
                Text::t('The Doctor shows what’s wrong there, and how to fix it.'),
                Text::t('Open the Doctor'),
                'livehand/seo/doctor',
            );
        }
        $lines = [];
        $finished = $summary['dateFinished'] !== '' ? strtotime($summary['dateFinished']) : false;
        if ($finished !== false) {
            $lines[] = ['text' => Text::t('Last checked {date}.', ['date' => \Illuminate\Support\Carbon::createFromTimestamp($finished)->diffForHumans()])];
        }

        return self::card('doctor', $title, $status,
            Text::t('{broken} broken, {problem} with problems, {ok} OK.', ['broken' => $summary['broken'], 'problem' => $summary['problem'], 'ok' => $summary['ok']]),
            $lines, Text::t('Open the Doctor'), 'livehand/seo/doctor');
    }

    /**
     * @param ?array{count: int, path: string} $newPages see newPages()
     * @return array<string, mixed>|null
     */
    private function issuesCard(User $user, ?array $newPages): ?array
    {
        if (!Feature::LocalChecks->enabled() || !$user->can(Plugin::PERMISSION_ISSUES)) {
            return null;
        }
        $siteId = self::siteScope($user);
        if ($siteId === false) {
            return null;
        }
        $findings = app(Findings::class);
        $counts = $findings->counts($siteId);
        $title = Text::t('Page issues');
        $checked = $findings->checkedCount($siteId);
        // What the identity lacks is on every page, and fixed in one place.
        $canAdd = $user->can(Plugin::PERMISSION_DEFAULTS);
        $gaps = app(Identity::class)->gaps($siteId);
        $lines = array_map(static fn (array $gap): array => ['text' => $gap['text'], 'url' => $canAdd ? $gap['url'] : null], $gaps);
        if ($gaps !== []) {
            $this->addStep(
                'identity',
                $gaps[0]['text'],
                match (true) {
                    !$canAdd => Text::t('Someone who may edit the SEO defaults can add it.'),
                    !Cms::config()->allowAdminChanges => Text::t('It’s on every page. Add it where admin changes are allowed, then deploy.'),
                    default => Text::t('It’s on every page, and you only have to add it once.'),
                },
                Text::t('Open Identity'),
                $canAdd ? $gaps[0]['url'] : null,
            );
        }
        if ($checked === 0) {
            return self::card('issues', $title, $lines !== [] ? self::STATUS_PROBLEM : self::STATUS_INFO,
                Text::t('No pages have been checked yet.'), $lines, Text::t('Open SEO issues'), 'livehand/seo/issues');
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
            ? Text::t('Nothing to fix on the {count, number} pages checked.', ['count' => $checked])
            : Text::t('Kinds of issue found on the {count, number} pages checked: {critical, number} critical, {warnings, number} {warnings, plural, =1{warning} other{warnings}}, {others, number} {others, plural, =1{suggestion} other{suggestions}}.', ['critical' => $critical, 'warnings' => $warnings, 'others' => count($counts) - $critical - $warnings, 'count' => $checked]);

        foreach (array_slice($counts, 0, 3, true) as $id => $count) {
            $lines[] = [
                'text' => Text::t('{issue}: {count, plural, =1{1 page} other{# pages}}', ['issue' => FindingText::label($id), 'count' => $count]),
                'url' => Url::cpUrl('livehand/seo/issues', ['check' => $id]),
            ];
        }
        // The counts have the most serious first.
        $first = array_key_first($counts);
        $kind = match ($first !== null && isset(Catalog::all()[$first]) ? Catalog::get($first)['severity'] : null) {
            Severity::Critical => 'critical',
            Severity::Warning => 'warning',
            Severity::Opportunity => 'suggestion',
            default => null,
        };
        if ($first !== null && $kind !== null) {
            $this->addStep(
                $kind,
                Text::t('{issue}: {count, plural, =1{1 page} other{# pages}}', ['issue' => FindingText::label($first), 'count' => $counts[$first]]),
                FindingText::toFix($first),
                Text::t('See the pages'),
                'livehand/seo/issues?check='.$first,
            );
        }
        if ($newPages) {
            $lines[] = [
                'text' => Text::t('{count, plural, =1{1 new page without an entry} other{# new pages without an entry}}', ['count' => $newPages['count']]),
                'url' => Url::cpUrl($newPages['path']),
            ];
        }

        return self::card('issues', $title, $status, $headline, $lines, Text::t('Open SEO issues'), 'livehand/seo/issues');
    }

    /** @return array<string, mixed>|null */
    private function redirectsCard(User $user): ?array
    {
        if (!Feature::Redirects->enabled() || !$user->can(Plugin::PERMISSION_REDIRECTS)) {
            return null;
        }
        $since = now()->utc()->subDays(self::DAYS);
        $status = self::STATUS_OK;
        $lines = [];

        $total = (int)DB::table('livehandseo_redirects')->where(['enabled' => true])->count();
        $used = (int)DB::table('livehandseo_redirects')->where(['enabled' => true])->where('lastHitAt', '>=', $since)->count();
        $headline = $total === 0
            ? Text::t('No redirects yet.')
            : Text::t('{used, number} of {total, plural, =1{1 redirect} other{# redirects}} used this week.', ['used' => $used, 'total' => $total]);

        $checks = app(RedirectChecks::class);
        if ($checks->isChecking() && $total > 0) {
            $issues = $checks->report()['issues'];
            $liveErrors = count(RedirectChecks::idsWith(['issues' => $issues], RedirectChecks::LIVE_ERROR));
            if ($liveErrors > 0) {
                $lines[] = [
                    'text' => Text::t('{count, plural, =1{1 redirect ends} other{# redirects end}} in an error when followed.', ['count' => $liveErrors]),
                    'url' => Url::cpUrl('livehand/seo/redirects'),
                ];
            }
            if ($issues !== []) {
                $serious = count(array_filter($issues, static fn(array $list): bool => in_array(Severity::Critical->value, array_column($list, 'severity'), true)));
                $status = $serious > 0 ? self::STATUS_BROKEN : self::STATUS_PROBLEM;
                $text = Text::t('{count, plural, =1{1 redirect needs attention.} other{# redirects need attention.}}', ['count' => count($issues)]);
                $lines[] = ['text' => $text, 'url' => Url::cpUrl('livehand/seo/redirects')];
                $this->addStep('redirects', $text, Text::t('The list shows what’s wrong with each, and how to fix it.'), Text::t('Open redirects'), 'livehand/seo/redirects');
            }
        }

        if (Feature::NotFoundLog->enabled() && Plugin::settings()->notFoundLog) {
            $recent = DB::table('livehandseo_404s')->where('ignored', false)->where('lastSeenAt', '>=', $since)
                ->orderByDesc('hitCount')->orderByDesc('id');
            $count = (int)(clone $recent)->count();
            $lines[] = [
                'text' => Text::t('{count, plural, =0{No addresses returned “not found” this week.} =1{1 address returned “not found” this week.} other{# addresses returned “not found” this week.}}', ['count' => $count]),
                'url' => $count > 0 ? Url::cpUrl('livehand/seo/404s') : null,
            ];
            foreach ($recent->limit(3)->get() as $row) {
                $lines[] = ['text' => '/' . ltrim((string)$row->uri, '/') . ' · ' . Text::t('{count, plural, =1{1 request} other{# requests}} since first seen', ['count' => (int)$row->hitCount])];
            }
        }

        return self::card('redirects', Text::t('Redirects and 404s'), $status, $headline, $lines, Text::t('Open redirects'), 'livehand/seo/redirects');
    }

    /** @return array<string, mixed>|null */
    private function crawlersCard(User $user): ?array
    {
        $traffic = app(AiTraffic::class);
        if (!$user->can(Plugin::PERMISSION_TRAFFIC) || !$traffic->isCounting()) {
            return null;
        }
        $report = $traffic->report(null, self::DAYS);
        $totals = $report['totals'];
        $errors = array_sum(array_map(static fn ($group) => array_sum(array_column($group, 'errors')), $report['bots']));
        $lines = [
            ['text' => Text::t('AI crawlers: {count, plural, =1{1 visit} other{# visits}}', ['count' => $totals['ai'] ?? 0])],
        ];
        if (($totals['fake'] ?? 0) > 0) {
            $lines[] = ['text' => Text::t('Fake crawlers caught: {count, plural, =1{1 visit} other{# visits}}', ['count' => $totals['fake']])];
        }
        if (($totals['referrals'] ?? 0) > 0) {
            $lines[] = ['text' => Text::t('Visitors sent by AI assistants: {count, number}', ['count' => $totals['referrals']])];
        }
        if ($errors > 0) {
            $lines[] = ['text' => Text::t('Crawler visits that got an error or “not found”: {count, number}', ['count' => $errors])];
        }
        if ($traffic->silence() !== null) {
            // Not a step of its own: it's on the "Get found" list, where it can be marked as done.
            $lines[] = [
                'text' => Text::t('No AI search crawler came by in the last {days} days.', ['days' => CrawlerSilence::DAYS]),
                'url' => Url::cpUrl('livehand/seo/ai-traffic'),
            ];
        }

        // Crawlers asking for missing pages is normal; the 404 and Doctor cards flag what to fix.
        // No visits at all is neither good nor bad: a new site, or one nobody links to yet.
        return self::card('crawlers', Text::t('Crawlers'), array_sum($totals) > 0 ? self::STATUS_OK : self::STATUS_INFO,
            Text::t('Search engines visited {count, plural, =1{once} other{# times}} this week.', ['count' => $totals['search'] ?? 0]),
            $lines, Text::t('Open AI traffic'), 'livehand/seo/ai-traffic');
    }

    /**
     * @param array{status: string, headline: string}|null $access what keeps search engines away (SearchAccess::note())
     * @return array<string, mixed>|null
     */
    private function sitemapsCard(User $user, ?array $access): ?array
    {
        if (!$user->can(Plugin::PERMISSION_DEFAULTS) || !Feature::Sitemaps->enabled() || !Plugin::settings()->sitemapsEnabled) {
            return null;
        }
        $listed = Pages::listed(null)->count();
        foreach (array_unique(array_map(static fn (TemplatePage $page): int => $page->siteId, PageList::listed(null))) as $siteId) {
            $site = app(Sites::class)->getSiteById($siteId);
            $listed += $site?->hasUrls ? count(PageList::sitemapRows($site)) : 0;
        }
        $hidden = Pages::live(null)->where('p.indexable', false)->count();
        $status = $access['status'] ?? self::STATUS_OK;
        $lines = [
            ['text' => $access['headline'] ?? Text::t('Nothing here blocks search engines.')],
            ['text' => Text::t('Kept out of search on purpose: {count, plural, =1{1 page} other{# pages}}', ['count' => $hidden])],
        ];
        $indexNow = app(\LiveHand\Seo\Background\IndexNow::class);
        if ($indexNow->isActive()) {
            $last = $indexNow->recent(1)[0] ?? null;
            if ($last !== null) {
                if (!$last['ok'] && $status !== self::STATUS_BROKEN) {
                    $status = self::STATUS_PROBLEM;
                }
                $text = $last['ok']
                    ? Text::t('Search engines last told about changes {date}.', ['date' => \Illuminate\Support\Carbon::parse($last['dateCreated'], 'UTC')->diffForHumans()])
                    : Text::t('The last IndexNow submission failed: {message}', ['message' => $last['message']]);
                $lines[] = ['text' => $text];
                if (!$last['ok']) {
                    $this->addStep('indexnow', $text, null, Text::t('Open sitemaps'), 'livehand/seo/sitemaps#indexnow');
                }
            }
        }
        return self::card('sitemaps', Text::t('Sitemaps and indexing'), $status,
            Text::t('{count, plural, =1{1 page} other{# pages}} listed in sitemaps.', ['count' => $listed]),
            $lines, Text::t('Open sitemaps'), 'livehand/seo/sitemaps');
    }

    /** @return array<string, mixed>|null */
    private function pluginCard(User $user): ?array
    {
        if (!$user->isAdmin() && !$user->can('utility:updates')) {
            return null;
        }
        $plugin = Plugin::getInstance();
        $status = self::STATUS_OK;
        $lines = [];
        $headline = Text::t('Version {version}.', ['version' => $plugin->version]);

        // Only use the local result. Opening a dashboard must never check for updates.
        $link = null;
        $updates = Cache::get(\CraftCms\Cms\Update\Updates::class);
        if ($updates instanceof \CraftCms\Cms\Update\Data\Updates) {
            $update = $updates->plugins[$plugin->handle] ?? null;
            if ($update && $update->hasReleases()) {
                $status = self::STATUS_PROBLEM;
                $latest = $update->latest()->version ?? '';
                $headline = Text::t('Version {version}. {latest} is available.', ['version' => $plugin->version, 'latest' => $latest]);
                if (app(Utilities::class)->checkAuthorization(UpdatesUtility::class)) {
                    $link = 'utilities/updates';
                    $this->addStep('update', Text::t('{name} {version} is available.', ['name' => $plugin->productName(), 'version' => $latest]), null, Text::t('See updates'), $link);
                }
            } else {
                $headline = Text::t('Version {version}, up to date.', ['version' => $plugin->version]);
            }
        }

        $failures = $this->recentFailures();
        if ($failures !== []) {
            $status = self::STATUS_PROBLEM;
            $text = Text::t('{count, plural, =1{1 background job failed this week} other{# background jobs failed this week}}, most recently: {job}', ['count' => count($failures), 'job' => $failures[0]['job']]);
            $canOpen = app(Utilities::class)->checkAuthorization(QueueManager::class);
            $lines[] = ['text' => $text, 'url' => $canOpen ? Url::cpUrl('utilities/queue-manager') : null];
            if ($canOpen) {
                $this->addStep('jobs', $text, null, Text::t('Open the queue'), 'utilities/queue-manager');
            }
        }

        return self::card('plugin', $plugin->productName(), $status, $headline, $lines,
            $link ? Text::t('See updates') : null, $link);
    }

    // Helpers -------------------------------------------------------------

    /**
     * @param list<array{text: string, url?: string|null}> $lines
     * @return array{key: string, title: string, status: string, headline: string, lines: list<array{text: string, url?: string|null}>, link: array{label: string, url: string}|null}
     */
    private static function card(string $key, string $title, string $status, string $headline, array $lines, ?string $linkLabel, ?string $linkPath): array
    {
        if ($linkPath && str_starts_with($linkPath, 'livehand/') && !\Illuminate\Support\Facades\Route::has('livehand-seo.'.basename($linkPath))) {
            $linkPath = null;
            foreach ($lines as &$line) {
                unset($line['url']);
            }
        }
        return [
            'key' => $key,
            'title' => $title,
            'status' => $status,
            'headline' => $headline,
            'lines' => $lines,
            'link' => $linkLabel !== null && $linkPath !== null ? ['label' => $linkLabel, 'url' => Url::cpUrl($linkPath)] : null,
        ];
    }

    /**
     * Which site the issue counts cover: all sites (null) when the user may
     * edit all of them, else the first they may edit; false if none.
     */
    private static function siteScope(User $user): int|null|false
    {
        $sites = app(Sites::class);
        $editable = $sites->getEditableSites();
        if (count($editable) === count($sites->getAllSites())) {
            return null;
        }

        return $editable->isEmpty() ? false : $editable->first()->id;
    }

    private function setupCard(User $user): ?array
    {
        $setup = app(Setup::class);
        if (!$setup->shouldOffer($user)) {
            return null;
        }
        $left = array_filter($setup->steps($user), static fn(array $step): bool => !$step['done'] && !$step['optional']);
        if ($left === []) {
            return null;
        }

        $headline = Text::t('{count, plural, =1{1 setup step is left.} other{# setup steps are left.}}', ['count' => count($left)]);
        $this->addStep('setup', $headline, null, Text::t('Continue setup'), 'livehand/seo/setup');

        return self::card('setup', Text::t('Set up'), self::STATUS_PROBLEM, $headline, [], Text::t('Continue setup'), 'livehand/seo/setup');
    }
}
