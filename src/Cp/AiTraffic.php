<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Feature;
use CraftCms\Cms\Cms;
use CraftCms\Cms\GarbageCollection\Events\RunningGarbageCollection;
use CraftCms\Cms\Site\Sites;
use DateTime;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\FailSafe;
use LiveHand\Seo\Engine\Analytics\RequestKind;
use LiveHand\Seo\Engine\Crawl\Bot;
use LiveHand\Seo\Engine\Crawl\BotAccess;
use LiveHand\Seo\Engine\Crawl\BotPurpose;
use LiveHand\Seo\Engine\Crawl\BotRegistry;
use LiveHand\Seo\Engine\Crawl\BotVerifier;
use LiveHand\Seo\Engine\Crawl\CrawlerSilence;
use LiveHand\Seo\Engine\Import\Csv;
use LiveHand\Seo\Engine\Redirect\RedirectPath;

final class AiTraffic
{
    public const RETENTION_DAYS = 90;

    /** The report periods offered, in days. */
    public const PERIODS = [7, 30];

    /** Landing pages listed in the report. */
    private const TOP_PAGES = 20;

    /** Purposes shown in the report, in order. */
    private const PURPOSES = [BotPurpose::AiSearch, BotPurpose::AiUserFetch, BotPurpose::AiTraining, BotPurpose::Search];

    public function isCounting(): bool
    {
        return Plugin::settings()->aiTraffic && Feature::BotAnalytics->enabled();
    }

    public function handle(RunningGarbageCollection $event): void
    {
        FailSafe::run(fn () => $this->prune());
    }

    /**
     * @param ?string $bot A crawler in the registry
     * @param ?string $source The AI assistant which sent a person here
     */
    public function count(Request $request, int $status, ?string $bot, ?string $source): void
    {
        $siteId = (int)app(Sites::class)->getCurrentSite()->id;
        $path = $request->path();
        if ($bot !== null) {
            $verdict = BotVerifier::UNCHECKED;
            $verification = app(BotVerification::class);
            $verification->pruneIfDue();
            $known = BotRegistry::find($bot);
            if ($known !== null && BotVerifier::canVerify($known) && $verification->isEnabled()) {
                $verification->noteProxy($request);
                $verdict = $verification->verdictFor($known, $request->ip(), $siteId, $path, $status);
            }
            if ($verdict !== null) {
                $this->recordBot($siteId, $bot, $path, $status, null, $verdict);
            }
        } elseif ($source !== null && $status >= 200 && $status < 300 && RequestKind::of($path) === RequestKind::Page) {
            $this->recordReferral($siteId, $source, $path);
        }
    }

    public function recordBot(int $siteId, string $bot, string $path, int $status, ?DateTime $at = null, string $verdict = BotVerifier::UNCHECKED): void
    {
        $at ??= new DateTime();
        $now = TrafficRows::utc($at);
        $lastPath = mb_substr('/' . ltrim($path, '/'), 0, 255);
        TrafficRows::count('livehandseo_bot_hits', [
            'siteId' => $siteId,
            'day' => self::day($at),
            'bot' => mb_substr($bot, 0, 64),
            'kind' => RequestKind::of($path)->value,
            'statusClass' => max(1, min(5, intdiv($status, 100))),
            'verdict' => $verdict,
            'hits' => 1,
            'lastPath' => $lastPath,
            'lastSeenAt' => $now,
        ], [
            'hits' => TrafficRows::add('livehandseo_bot_hits', 1),
            'lastPath' => $lastPath,
            'lastSeenAt' => $now,
        ]);
    }

    /**
     * Adds requests counted elsewhere (BotVerification's, once checked) to
     * a daily count. The last path moves only if these are newer.
     */
    public function addHits(int $siteId, string $day, string $bot, string $kind, int $statusClass, string $verdict, int $hits, ?string $lastPath, string $lastSeenAt): void
    {
        $t = 'livehandseo_bot_hits';
        TrafficRows::upsert($t, [
            'siteId' => $siteId,
            'day' => $day,
            'bot' => $bot,
            'kind' => $kind,
            'statusClass' => $statusClass,
            'verdict' => $verdict,
            'hits' => $hits,
            'lastPath' => $lastPath,
            'lastSeenAt' => $lastSeenAt,
        ], [
            'hits' => TrafficRows::add($t, $hits),
            'lastPath' => TrafficRows::latest('lastPath'),
            'lastSeenAt' => TrafficRows::latest('lastSeenAt'),
        ]);
    }

    /** Counts one visit an AI assistant referred. */
    public function recordReferral(int $siteId, string $source, string $path, ?DateTime $at = null): void
    {
        $at ??= new DateTime();
        $now = TrafficRows::utc($at);
        // Shown with a leading slash; the home page is "/".
        $uri = '/' . RedirectPath::normalize($path);
        TrafficRows::count('livehandseo_ai_referrals', [
            'siteId' => $siteId,
            'day' => self::day($at),
            'source' => mb_substr($source, 0, 32),
            'uriHash' => RedirectPath::hash($uri),
            'uri' => mb_substr($uri, 0, 255),
            'hits' => 1,
            'lastSeenAt' => $now,
        ], [
            'hits' => TrafficRows::add('livehandseo_ai_referrals', 1),
            'lastSeenAt' => $now,
        ]);
    }

    /** Forgets counts older than RETENTION_DAYS. Run with Craft's garbage collection. */
    public function prune(): int
    {
        app(BotVerification::class)->prune();
        $today = new DateTime('now', new DateTimeZone(Cms::timezone()));
        $cutoff = self::day($today->modify('-' . (self::RETENTION_DAYS - 1) . ' days'));

        return DB::table('livehandseo_bot_hits')->where('day', '<', $cutoff)->delete()
            + DB::table('livehandseo_ai_referrals')->where('day', '<', $cutoff)->delete();
    }

    /** Removes every count, for one site or all. */
    public function clear(?int $siteId = null): int
    {
        $condition = $siteId !== null ? ['siteId' => $siteId] : [];

        return app(BotVerification::class)->clear($siteId)
            + DB::table('livehandseo_bot_hits')->where($condition)->delete() + DB::table('livehandseo_ai_referrals')->where($condition)->delete();
    }

    // The CP screen ----------------------------------------------------------

    /**
     * The daily counts behind the report, one row per day, site and
     * crawler (with what it asked for, the answer and its check) or AI
     * source (with the page it sent visitors to), for spreadsheets and
     * client reports. Values are fixed English words, so formulas and pivot
     * tables keep working whatever the control panel's language.
     *
     * @param int $days the last $days days, today included (at most RETENTION_DAYS)
     */
    public function exportCsv(?int $siteId, int $days): string
    {
        $days = max(1, min(self::RETENTION_DAYS, $days));
        $today = new DateTime('now', new DateTimeZone(Cms::timezone()));
        $to = $today->format('Y-m-d');
        $from = (clone $today)->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $bots = [];
        foreach (BotRegistry::all() as $bot) {
            if (!$bot->tokenOnly && in_array($bot->purpose, self::PURPOSES, true)) {
                $bots[$bot->token] = $bot;
            }
        }
        $sites = [];
        foreach (app(Sites::class)->getAllSites(true) as $site) {
            $sites[(int)$site->id] = $site->handle;
        }

        $rows = (function() use ($siteId, $from, $to, $bots, $sites): \Generator {
            $crawlers = DB::table('livehandseo_bot_hits')
                ->select(['day', 'siteId', 'bot', 'kind', 'statusClass', 'verdict', DB::raw('SUM(hits) as hits')])
                ->whereBetween('day', [$from, $to])
                ->when($siteId, fn ($q) => $q->where('siteId', $siteId))
                ->groupBy(['day', 'siteId', 'bot', 'kind', 'statusClass', 'verdict'])
                ->orderBy('day')->orderBy('siteId')->orderBy('bot')->orderBy('kind')->orderBy('statusClass')->orderBy('verdict');
            foreach ($crawlers->lazy(500) as $object) {
                $row = (array)$object;
                $bot = $bots[(string)$row['bot']] ?? null;
                if ($bot === null) {
                    continue;
                }
                yield [
                    self::storedDay($row['day']),
                    $sites[(int)$row['siteId']] ?? (string)$row['siteId'],
                    'crawler',
                    $bot->token,
                    $bot->operator,
                    self::purposeWord($bot->purpose),
                    (string)$row['kind'],
                    (int)$row['statusClass'] . 'xx',
                    match (true) {
                        $row['verdict'] === BotVerifier::VERIFIED => 'verified',
                        $row['verdict'] === BotVerifier::FAKE => 'fake',
                        BotVerifier::canVerify($bot) => 'not checked',
                        default => 'can’t be checked',
                    },
                    (string)(int)$row['hits'],
                ];
            }

            $referrals = DB::table('livehandseo_ai_referrals')
                ->select(['day', 'siteId', 'source', 'uri', DB::raw('SUM(hits) as hits')])
                ->whereBetween('day', [$from, $to])
                ->when($siteId, fn ($q) => $q->where('siteId', $siteId))
                ->groupBy(['day', 'siteId', 'source', 'uri'])
                ->orderBy('day')->orderBy('siteId')->orderBy('source')->orderBy('uri');
            foreach ($referrals->lazy(500) as $object) {
                $row = (array)$object;
                yield [
                    self::storedDay($row['day']),
                    $sites[(int)$row['siteId']] ?? (string)$row['siteId'],
                    'referral',
                    (string)$row['source'],
                    '',
                    'visit',
                    '/' . ltrim((string)$row['uri'], '/'),
                    '',
                    '',
                    (string)(int)$row['hits'],
                ];
            }
        })();

        return Csv::write(['date', 'site', 'type', 'name', 'operator', 'purpose', 'requested', 'status', 'checked', 'count'], $rows);
    }

    /**
     * Whether something in front of the site may turn AI search crawlers away: how often
     * Google came by lately, and which of them never did though robots.txt lets them in
     * (see CrawlerSilence). Only said about the public site, while nothing here keeps
     * search engines away.
     *
     * @param list<int> $siteIds those at one address, whose robots.txt counts; all sites if empty
     * @return array{google: int, crawlers: list<string>}|null
     */
    public function silence(array $siteIds = []): ?array
    {
        if (!$this->isCounting() || !SearchAccess::isProduction() || SearchAccess::check() !== null) {
            return null;
        }
        $today = new DateTime('today', new DateTimeZone(Cms::timezone()));
        $hits = DB::table('livehandseo_bot_hits')->when($siteIds, fn ($q) => $q->whereIn('siteId', $siteIds));
        $first = self::storedDay((clone $hits)->min('day'));
        if ($first === '') {
            return null;
        }
        $isVerifying = app(BotVerification::class)->isEnabled();
        $visits = [];
        $rows = $hits->select(['bot', 'verdict', DB::raw('SUM(hits) as hits')])
            ->where('day', '>=', (clone $today)->modify('-'.(CrawlerSilence::DAYS - 1).' days')->format('Y-m-d'))
            ->where('verdict', '<>', BotVerifier::FAKE)
            ->groupBy(['bot', 'verdict'])->get();
        foreach ($rows as $row) {
            // Anyone can call themselves Googlebot. Where crawlers are checked, only its real visits count here.
            if ($row->bot !== 'Googlebot' || !$isVerifying || $row->verdict === BotVerifier::VERIFIED) {
                $visits[(string)$row->bot] = ($visits[(string)$row->bot] ?? 0) + (int)$row->hits;
            }
        }
        $crawl = app(Crawl::class);
        $site = $siteIds !== [] ? app(Sites::class)->getSiteById($siteIds[0]) : null;

        return CrawlerSilence::check(
            $visits,
            (int)(new DateTime($first, $today->getTimezone()))->diff($today)->days + 1,
            BotAccess::check($crawl->servedRobotsTxt($site), $crawl->policy()),
        );
    }

    /** A stored DATE column as Y-m-d (some drivers add a time). */
    private static function storedDay(mixed $value): string
    {
        return substr((string)$value, 0, 10);
    }

    private static function purposeWord(BotPurpose $purpose): string
    {
        return match ($purpose) {
            BotPurpose::Search => 'search engine',
            BotPurpose::AiSearch => 'AI search',
            BotPurpose::AiUserFetch => 'AI assistant',
            BotPurpose::AiTraining => 'AI training',
        };
    }

    /**
     * The last $days days (today included) against the $days before them,
     * for one site or all.
     *
     * @return array{
     *     from: string,
     *     to: string,
     *     totals: array<string, int>,
     *     fakes: list<array<string, mixed>>,
     *     pending: int,
     *     kinds: array<string, int>,
     *     bots: array<string, list<array<string, mixed>>>,
     *     daily: list<array{day: string, ai: int, search: int, referrals: int}>,
     *     dailyMax: array{ai: int, referrals: int},
     *     sources: list<array{source: string, hits: int, previous: int}>,
     *     pages: list<array{uri: string, hits: int, sources: list<string>}>,
     * }
     */
    public function report(int|array|null $siteId, int $days = 30): array
    {
        $days = max(1, min(self::RETENTION_DAYS >> 1, $days));
        $today = new DateTime('now', new DateTimeZone(Cms::timezone()));
        $to = $today->format('Y-m-d');
        $from = (clone $today)->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $previousTo = (clone $today)->modify('-' . $days . ' days')->format('Y-m-d');
        $previousFrom = (clone $today)->modify('-' . (2 * $days - 1) . ' days')->format('Y-m-d');

        $botQuery = fn(string $start, string $end): Builder => DB::table('livehandseo_bot_hits')
            ->whereBetween('day', [$start, $end])
            ->when($siteId, fn ($q) => $q->whereIn('siteId', (array)$siteId));
        $referralQuery = fn(string $start, string $end): Builder => DB::table('livehandseo_ai_referrals')
            ->whereBetween('day', [$start, $end])
            ->when($siteId, fn ($q) => $q->whereIn('siteId', (array)$siteId));

        // Crawlers ------------------------------------------------------------
        $byBot = [];
        foreach (BotRegistry::all() as $bot) {
            if (!$bot->tokenOnly && in_array($bot->purpose, self::PURPOSES, true)) {
                $byBot[$bot->token] = ['bot' => $bot, 'checkable' => BotVerifier::canVerify($bot), 'hits' => 0, 'previous' => 0, 'verified' => 0, 'fake' => 0, 'fakePrevious' => 0, 'kinds' => [], 'errors' => 0, 'lastSeenAt' => null, 'lastPath' => null, 'fakeLastSeenAt' => null, 'fakeLastPath' => null, 'allowed' => null];
            }
        }
        $totals = ['ai' => 0, 'aiPrevious' => 0, 'search' => 0, 'searchPrevious' => 0, 'referrals' => 0, 'referralsPrevious' => 0, 'fake' => 0, 'fakePrevious' => 0];
        $kinds = array_fill_keys(array_map(static fn(RequestKind $kind): string => $kind->value, RequestKind::cases()), 0);

        $rows = $botQuery($from, $to)
            ->select(['bot', 'kind', 'statusClass', 'verdict', DB::raw('SUM(hits) as hits'), DB::raw('MAX('.DB::connection()->getQueryGrammar()->wrap('lastSeenAt').') as '.DB::connection()->getQueryGrammar()->wrap('lastSeenAt'))])
            ->groupBy(['bot', 'kind', 'statusClass', 'verdict'])
            ->get()->map(static fn ($row) => (array)$row)->all();
        foreach ($rows as $row) {
            $token = (string)$row['bot'];
            if (!isset($byBot[$token])) {
                continue;
            }
            $hits = (int)$row['hits'];
            // Fakes are listed apart, never counted as the crawler's.
            if ($row['verdict'] === BotVerifier::FAKE) {
                $byBot[$token]['fake'] += $hits;
                $totals['fake'] += $hits;
                $seen = Dates::local($row['lastSeenAt']);
                $byBot[$token]['fakeLastSeenAt'] = self::latest($byBot[$token]['fakeLastSeenAt'], $seen);
                continue;
            }
            if ($row['verdict'] === BotVerifier::VERIFIED) {
                $byBot[$token]['verified'] += $hits;
            }
            $entry = &$byBot[$token];
            $entry['hits'] += $hits;
            self::countKind($entry['kinds'], (string)$row['kind'], $hits);
            if ((int)$row['statusClass'] >= 4) {
                $entry['errors'] += $hits;
            }
            $seen = Dates::local($row['lastSeenAt']);
            $entry['lastSeenAt'] = self::latest($entry['lastSeenAt'], $seen);
            unset($entry);
            if ($byBot[$token]['bot']->purpose === BotPurpose::Search) {
                $totals['search'] += $hits;
            } else {
                $totals['ai'] += $hits;
                self::countKind($kinds, (string)$row['kind'], $hits);
            }
        }

        $previous = $botQuery($previousFrom, $previousTo)
            ->select(['bot', 'verdict', DB::raw('SUM(hits) as hits')])
            ->groupBy(['bot', 'verdict'])
            ->get()->map(static fn ($row) => (array)$row)->all();
        foreach ($previous as $row) {
            $token = (string)$row['bot'];
            if (!isset($byBot[$token])) {
                continue;
            }
            if ($row['verdict'] === BotVerifier::FAKE) {
                $byBot[$token]['fakePrevious'] += (int)$row['hits'];
                $totals['fakePrevious'] += (int)$row['hits'];
                continue;
            }
            $byBot[$token]['previous'] += (int)$row['hits'];
            $key = $byBot[$token]['bot']->purpose === BotPurpose::Search ? 'searchPrevious' : 'aiPrevious';
            $totals[$key] += (int)$row['hits'];
        }

        // The latest row per crawler holds its last path (and the latest fake row, a fake's).
        $latest = $botQuery($from, $to)
            ->select(['bot', 'verdict', 'lastPath', 'lastSeenAt'])
            ->orderByDesc('lastSeenAt')->orderByDesc('id')
            ->limit(2000)
            ->get()->map(static fn ($row) => (array)$row)->all();
        foreach ($latest as $row) {
            $token = (string)$row['bot'];
            $key = $row['verdict'] === BotVerifier::FAKE ? 'fakeLastPath' : 'lastPath';
            if (isset($byBot[$token]) && $byBot[$token][$key] === null) {
                $byBot[$token][$key] = $row['lastPath'];
            }
        }

        // What robots.txt tells each crawler.
        $site = is_int($siteId) ? app(Sites::class)->getSiteById($siteId) : null;
        $crawl = app(Crawl::class);
        foreach (BotAccess::check($crawl->servedRobotsTxt($site), $crawl->policy()) as $access) {
            if (isset($byBot[$access->bot->token])) {
                $byBot[$access->bot->token]['allowed'] = $access->allowed;
            }
        }

        $bots = [];
        foreach (self::PURPOSES as $purpose) {
            $group = array_values(array_filter($byBot, static fn(array $entry): bool => $entry['bot']->purpose === $purpose));
            usort($group, static fn(array $a, array $b): int => [$b['hits'], $b['previous']] <=> [$a['hits'], $a['previous']]);
            $bots[$purpose->value] = $group;
        }

        // Day by day -----------------------------------------------------------
        $daily = [];
        for ($day = new DateTime($from); $day->format('Y-m-d') <= $to; $day->modify('+1 day')) {
            $daily[$day->format('Y-m-d')] = ['day' => $day->format('Y-m-d'), 'ai' => 0, 'search' => 0, 'referrals' => 0];
        }
        $perDay = $botQuery($from, $to)->where('verdict', '<>', BotVerifier::FAKE)->select(['day', 'bot', DB::raw('SUM(hits) as hits')])->groupBy(['day', 'bot'])->get()->map(static fn ($row) => (array)$row)->all();
        foreach ($perDay as $row) {
            $day = substr((string)$row['day'], 0, 10);
            $bot = $byBot[(string)$row['bot']]['bot'] ?? null;
            if ($bot instanceof Bot && isset($daily[$day])) {
                $daily[$day][$bot->purpose === BotPurpose::Search ? 'search' : 'ai'] += (int)$row['hits'];
            }
        }
        $referralsPerDay = $referralQuery($from, $to)->select(['day', DB::raw('SUM(hits) as hits')])->groupBy(['day'])->get()->map(static fn ($row) => (array)$row)->all();
        foreach ($referralsPerDay as $row) {
            $day = substr((string)$row['day'], 0, 10);
            if (isset($daily[$day])) {
                $daily[$day]['referrals'] += (int)$row['hits'];
            }
        }
        $daily = array_values($daily);

        // Visits from AI assistants ----------------------------------------------
        $current = $referralQuery($from, $to)->select(['source', DB::raw('SUM(hits) as hits')])->groupBy(['source'])->get()->pluck('hits', 'source')->all();
        $before = $referralQuery($previousFrom, $previousTo)->select(['source', DB::raw('SUM(hits) as hits')])->groupBy(['source'])->get()->pluck('hits', 'source')->all();
        $sources = [];
        foreach (array_unique([...array_keys($current), ...array_keys($before)]) as $source) {
            $sources[] = ['source' => (string)$source, 'hits' => (int)($current[$source] ?? 0), 'previous' => (int)($before[$source] ?? 0)];
            $totals['referrals'] += (int)($current[$source] ?? 0);
            $totals['referralsPrevious'] += (int)($before[$source] ?? 0);
        }
        usort($sources, static fn(array $a, array $b): int => [$b['hits'], $b['previous'], $a['source']] <=> [$a['hits'], $a['previous'], $b['source']]);

        $top = $referralQuery($from, $to)
            ->select(['uriHash', DB::raw('MAX(uri) as uri'), DB::raw('SUM(hits) as hits')])
            ->groupBy(['uriHash'])
            ->orderByDesc('hits')->orderBy('uri')
            ->limit(self::TOP_PAGES)
            ->get()->map(static fn ($row) => (array)$row)->all();
        $pages = [];
        foreach ($top as $row) {
            $pages[(string)$row['uriHash']] = ['uri' => (string)$row['uri'], 'hits' => (int)$row['hits'], 'sources' => []];
        }
        if ($pages !== []) {
            $pageSources = $referralQuery($from, $to)
                ->select(['uriHash', 'source', DB::raw('SUM(hits) as hits')])
                ->whereIn('uriHash', array_keys($pages))
                ->groupBy(['uriHash', 'source'])
                ->orderByDesc('hits')->orderBy('source')
                ->get()->map(static fn ($row) => (array)$row)->all();
            foreach ($pageSources as $row) {
                $pages[(string)$row['uriHash']]['sources'][] = (string)$row['source'];
            }
        }

        $fakes = [];
        foreach ($byBot as $entry) {
            if ($entry['fake'] > 0 || $entry['fakePrevious'] > 0) {
                $fakes[] = $entry;
            }
        }
        usort($fakes, static fn(array $a, array $b): int => [$b['fake'], $b['fakePrevious']] <=> [$a['fake'], $a['fakePrevious']]);
        $verification = app(BotVerification::class);

        return [
            'from' => $from,
            'to' => $to,
            'totals' => $totals,
            'fakes' => $fakes,
            'pending' => $verification->pendingHits($siteId),
            'kinds' => $kinds,
            'bots' => $bots,
            'daily' => $daily,
            'dailyMax' => [
                'ai' => max(0, ...array_column($daily, 'ai')),
                'referrals' => max(0, ...array_column($daily, 'referrals')),
            ],
            'sources' => $sources,
            'pages' => array_values($pages),
        ];
    }

    /**
     * Known crawlers' requests of one kind (llms.txt, Markdown versions) in
     * the last $days days, for one site or all; null when AI traffic isn't
     * counted, so there's nothing to go by.
     */
    public function requestsOf(RequestKind $kind, ?int $siteId, int $days = 30): ?int
    {
        if (!$this->isCounting()) {
            return null;
        }

        return (int)DB::table('livehandseo_bot_hits')
            ->where(['kind' => $kind->value])
            ->where('day', '>=', self::day((new DateTime())->modify('-' . ($days - 1) . ' days')))
            ->when($siteId, fn ($q) => $q->where('siteId', $siteId))
            ->sum('hits');
    }

    private static function latest(?DateTime $previous, ?DateTime $seen): ?DateTime
    {
        return $seen && (!$previous || $seen > $previous) ? $seen : $previous;
    }

    public static function day(DateTime $at): string
    {
        return (clone $at)->setTimezone(new DateTimeZone(Cms::timezone()))->format('Y-m-d');
    }

    private static function countKind(array &$counts, string $key, int $hits): void
    {
        $counts[$key] = ($counts[$key] ?? 0) + $hits;
    }
}
