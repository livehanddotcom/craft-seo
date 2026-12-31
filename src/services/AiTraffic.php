<?php

namespace livehand\seo\services;

use Craft;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\web\Request;
use craft\web\Response;
use DateTime;
use DateTimeZone;
use livehand\seo\db\Table;
use livehand\seo\engine\Analytics\AiReferrer;
use livehand\seo\engine\Analytics\RequestKind;
use livehand\seo\engine\Crawl\Bot;
use livehand\seo\engine\Crawl\BotAccess;
use livehand\seo\engine\Crawl\BotPurpose;
use livehand\seo\engine\Crawl\BotRegistry;
use livehand\seo\engine\Crawl\BotVerifier;
use livehand\seo\engine\Crawl\CrawlerSilence;
use livehand\seo\engine\Import\Csv;
use livehand\seo\engine\NotFound\CrawlerDetector;
use livehand\seo\engine\Redirect\RedirectPath;
use livehand\seo\Feature;
use livehand\seo\helpers\Later;
use livehand\seo\helpers\SearchAccess;
use livehand\seo\helpers\SiteContexts;
use livehand\seo\Plugin;
use Throwable;
use yii\base\Component;
use yii\db\Expression;

/**
 * AI traffic: how often known crawlers (AI search, AI assistants, AI
 * training and, for comparison, search engines) ask for the site's pages,
 * Markdown versions, llms.txt, robots.txt and sitemaps, and how many visits
 * AI assistants send.
 *
 * Counted once each response is sent, by one upsert into a daily row, so
 * pages pay nothing they'd notice and ordinary visits write nothing.
 * Stored: per site and day, the crawler's name, what it asked for, the
 * response's status class and the last path; for referred visits, the
 * assistant's name and the landing page without its query string. Never
 * IP addresses, user agents, cookies or query strings.
 *
 * Pages a static cache or CDN answers never reach Craft, so they aren't
 * counted. User agents can be faked: search engine crawlers' addresses are
 * checked by BotVerification, and each count carries the verdict. Fakes
 * are left out of the totals and listed apart.
 */
class AiTraffic extends Component
{
    /** Days of counts kept: two report periods and some room. */
    public const RETENTION_DAYS = 90;

    /** The report periods offered, in days. */
    public const PERIODS = [7, 30];

    /** Landing pages listed in the report. */
    private const TOP_PAGES = 20;

    /** Purposes shown in the report, in order. */
    private const PURPOSES = [BotPurpose::AiSearch, BotPurpose::AiUserFetch, BotPurpose::AiTraining, BotPurpose::Search];

    private bool $counted = false;

    public function isCounting(): bool
    {
        $plugin = Plugin::getInstance();

        return $plugin->getSettings()->aiTraffic && $plugin->hasFeature(Feature::BotAnalytics);
    }

    /**
     * Counts the request a response was just sent for, if a known crawler
     * made it or an AI assistant referred it. Never throws.
     */
    public function afterSend(Response $response): void
    {
        if ($this->counted) {
            return;
        }
        $this->counted = true;
        try {
            $request = Craft::$app->getRequest();
            if (!$request instanceof Request || !$request->getIsSiteRequest() || $request->getIsActionRequest()
                || $request->getIsPreview() || !in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
                return;
            }
            $siteId = (int)Craft::$app->getSites()->getCurrentSite()->id;
            $path = $request->getPathInfo();
            $status = $response->getStatusCode();

            $bot = CrawlerDetector::detect($request->getUserAgent());
            if ($bot !== null) {
                // Self-declared bots that aren't in the registry aren't counted.
                if ($bot !== CrawlerDetector::OTHER) {
                    // The crawler or visitor never waits for the count's queries.
                    Later::finishResponse();
                    $verdict = BotVerifier::UNCHECKED;
                    $verification = Plugin::getInstance()->getBotVerification();
                    $verification->pruneIfDue();
                    $known = BotRegistry::find($bot);
                    if ($known !== null && BotVerifier::canVerify($known) && $verification->isEnabled()) {
                        $verification->noteProxy($request);
                        $verdict = $verification->verdictFor($known, $request->getUserIP(), $siteId, $path, $status);
                    }
                    if ($verdict !== null) {
                        $this->recordBot($siteId, $bot, $path, $status, null, $verdict);
                    }
                }

                return;
            }
            if ($status >= 200 && $status < 300 && RequestKind::of($path) === RequestKind::Page) {
                $utm = $request->getQueryParam('utm_source');
                $source = AiReferrer::detect($request->getReferrer(), is_string($utm) ? $utm : null);
                if ($source !== null) {
                    Later::finishResponse();
                    $this->recordReferral($siteId, $source, $path);
                }
            }
        } catch (Throwable $e) {
            Craft::warning('Couldn’t count AI traffic: ' . $e->getMessage(), __METHOD__);
        }
    }

    /** Counts one crawler request, with its address's verdict (BotVerifier). */
    public function recordBot(int $siteId, string $bot, string $path, int $status, ?DateTime $at = null, string $verdict = BotVerifier::UNCHECKED): void
    {
        $at ??= new DateTime();
        $now = Db::prepareDateForDb($at);
        $lastPath = mb_substr('/' . ltrim($path, '/'), 0, 255);
        // The table named: in PostgreSQL's ON CONFLICT … DO UPDATE a bare
        // column is ambiguous (the existing row or EXCLUDED).
        Db::upsert(Table::BOT_HITS, [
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
            'hits' => new Expression(Table::BOT_HITS . '.[[hits]] + 1'),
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
        $t = Table::BOT_HITS;
        Db::upsert($t, [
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
            'hits' => new Expression("$t.[[hits]] + :addHits", [':addHits' => $hits]),
            'lastPath' => new Expression("CASE WHEN $t.[[lastSeenAt]] < :addSeen1 THEN :addPath ELSE $t.[[lastPath]] END", [':addSeen1' => $lastSeenAt, ':addPath' => $lastPath]),
            'lastSeenAt' => new Expression("CASE WHEN $t.[[lastSeenAt]] < :addSeen2 THEN :addSeen3 ELSE $t.[[lastSeenAt]] END", [':addSeen2' => $lastSeenAt, ':addSeen3' => $lastSeenAt]),
        ]);
    }

    /** Counts one visit an AI assistant referred. */
    public function recordReferral(int $siteId, string $source, string $path, ?DateTime $at = null): void
    {
        $at ??= new DateTime();
        $now = Db::prepareDateForDb($at);
        // Shown with a leading slash; the home page is "/".
        $uri = '/' . RedirectPath::normalize($path);
        Db::upsert(Table::AI_REFERRALS, [
            'siteId' => $siteId,
            'day' => self::day($at),
            'source' => mb_substr($source, 0, 32),
            'uriHash' => RedirectPath::hash($uri),
            'uri' => mb_substr($uri, 0, 255),
            'hits' => 1,
            'lastSeenAt' => $now,
        ], [
            'hits' => new Expression(Table::AI_REFERRALS . '.[[hits]] + 1'),
            'lastSeenAt' => $now,
        ]);
    }

    /** Forgets counts older than RETENTION_DAYS. Run with Craft's garbage collection. */
    public function prune(): int
    {
        Plugin::getInstance()->getBotVerification()->prune();
        $today = new DateTime('now', new DateTimeZone(Craft::$app->getTimeZone()));
        $cutoff = self::day($today->modify('-' . (self::RETENTION_DAYS - 1) . ' days'));

        return Db::delete(Table::BOT_HITS, ['<', 'day', $cutoff])
            + Db::delete(Table::AI_REFERRALS, ['<', 'day', $cutoff]);
    }

    /** Removes every count, for one site or all. */
    public function clear(?int $siteId = null): int
    {
        $condition = $siteId !== null ? ['siteId' => $siteId] : '';

        return Plugin::getInstance()->getBotVerification()->clear($siteId)
            + Db::delete(Table::BOT_HITS, $condition) + Db::delete(Table::AI_REFERRALS, $condition);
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
        $today = new DateTime('now', new DateTimeZone(Craft::$app->getTimeZone()));
        $to = $today->format('Y-m-d');
        $from = (clone $today)->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $bots = [];
        foreach (BotRegistry::all() as $bot) {
            if (!$bot->tokenOnly && in_array($bot->purpose, self::PURPOSES, true)) {
                $bots[$bot->token] = $bot;
            }
        }
        $sites = [];
        foreach (Craft::$app->getSites()->getAllSites(true) as $site) {
            $sites[(int)$site->id] = $site->handle;
        }

        $rows = (function() use ($siteId, $from, $to, $bots, $sites): \Generator {
            $crawlers = (new Query())
                ->select(['day', 'siteId', 'bot', 'kind', 'statusClass', 'verdict', 'hits' => 'SUM([[hits]])'])
                ->from(Table::BOT_HITS)
                ->where(['between', 'day', $from, $to])
                ->andFilterWhere(['siteId' => $siteId])
                ->groupBy(['day', 'siteId', 'bot', 'kind', 'statusClass', 'verdict'])
                ->orderBy(['day' => SORT_ASC, 'siteId' => SORT_ASC, 'bot' => SORT_ASC, 'kind' => SORT_ASC, 'statusClass' => SORT_ASC, 'verdict' => SORT_ASC]);
            foreach ($crawlers->each(500) as $row) {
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

            $referrals = (new Query())
                ->select(['day', 'siteId', 'source', 'uri', 'hits' => 'SUM([[hits]])'])
                ->from(Table::AI_REFERRALS)
                ->where(['between', 'day', $from, $to])
                ->andFilterWhere(['siteId' => $siteId])
                ->groupBy(['day', 'siteId', 'source', 'uri'])
                ->orderBy(['day' => SORT_ASC, 'siteId' => SORT_ASC, 'source' => SORT_ASC, 'uri' => SORT_ASC]);
            foreach ($referrals->each(500) as $row) {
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
     * Whether something in front of the site may turn AI search crawlers
     * away: how often Google came by lately, and which of them never did
     * though robots.txt lets them in (see CrawlerSilence). Only said about
     * the public site, while nothing here keeps search engines away.
     *
     * @param list<int> $siteIds those at one address, whose robots.txt counts; all sites if empty
     * @return array{google: int, crawlers: list<string>}|null
     */
    public function silence(array $siteIds = []): ?array
    {
        if (!$this->isCounting() || !SiteContexts::isProduction() || SearchAccess::check() !== null) {
            return null;
        }
        $today = new DateTime('today', new DateTimeZone(Craft::$app->getTimeZone()));
        $hits = (new Query())->from(Table::BOT_HITS)->andFilterWhere(['siteId' => $siteIds]);
        $first = self::storedDay((clone $hits)->min('[[day]]'));
        if ($first === '') {
            return null;
        }
        $isVerifying = Plugin::getInstance()->getBotVerification()->isEnabled();
        $visits = [];
        $rows = (clone $hits)
            ->select(['bot', 'verdict', 'hits' => 'SUM([[hits]])'])
            ->andWhere(['>=', 'day', (clone $today)->modify('-' . (CrawlerSilence::DAYS - 1) . ' days')->format('Y-m-d')])
            ->andWhere(['not', ['verdict' => BotVerifier::FAKE]])
            ->groupBy(['bot', 'verdict'])
            ->all();
        foreach ($rows as $row) {
            // Anyone can call themselves Googlebot. Where crawlers are checked, only its real visits count here.
            if ($row['bot'] !== 'Googlebot' || !$isVerifying || $row['verdict'] === BotVerifier::VERIFIED) {
                $visits[(string)$row['bot']] = ($visits[(string)$row['bot']] ?? 0) + (int)$row['hits'];
            }
        }
        $crawl = Plugin::getInstance()->getCrawl();
        $site = $siteIds !== [] ? Craft::$app->getSites()->getSiteById($siteIds[0]) : null;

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
    public function report(?int $siteId, int $days = 30): array
    {
        $days = max(1, min(self::RETENTION_DAYS >> 1, $days));
        $today = new DateTime('now', new DateTimeZone(Craft::$app->getTimeZone()));
        $to = $today->format('Y-m-d');
        $from = (clone $today)->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $previousTo = (clone $today)->modify('-' . $days . ' days')->format('Y-m-d');
        $previousFrom = (clone $today)->modify('-' . (2 * $days - 1) . ' days')->format('Y-m-d');

        $botQuery = fn(string $start, string $end): Query => (new Query())
            ->from(Table::BOT_HITS)
            ->where(['between', 'day', $start, $end])
            ->andFilterWhere(['siteId' => $siteId]);
        $referralQuery = fn(string $start, string $end): Query => (new Query())
            ->from(Table::AI_REFERRALS)
            ->where(['between', 'day', $start, $end])
            ->andFilterWhere(['siteId' => $siteId]);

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
            ->select(['bot', 'kind', 'statusClass', 'verdict', 'hits' => 'SUM([[hits]])', 'lastSeenAt' => 'MAX([[lastSeenAt]])'])
            ->groupBy(['bot', 'kind', 'statusClass', 'verdict'])
            ->all();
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
                $seen = DateTimeHelper::toDateTime($row['lastSeenAt']) ?: null;
                if ($seen !== null && ($byBot[$token]['fakeLastSeenAt'] === null || $seen > $byBot[$token]['fakeLastSeenAt'])) {
                    $byBot[$token]['fakeLastSeenAt'] = $seen;
                }
                continue;
            }
            if ($row['verdict'] === BotVerifier::VERIFIED) {
                $byBot[$token]['verified'] += $hits;
            }
            $entry = &$byBot[$token];
            $entry['hits'] += $hits;
            $entry['kinds'][(string)$row['kind']] = ($entry['kinds'][(string)$row['kind']] ?? 0) + $hits;
            if ((int)$row['statusClass'] >= 4) {
                $entry['errors'] += $hits;
            }
            $seen = DateTimeHelper::toDateTime($row['lastSeenAt']) ?: null;
            if ($seen !== null && ($entry['lastSeenAt'] === null || $seen > $entry['lastSeenAt'])) {
                $entry['lastSeenAt'] = $seen;
            }
            unset($entry);
            if ($byBot[$token]['bot']->purpose === BotPurpose::Search) {
                $totals['search'] += $hits;
            } else {
                $totals['ai'] += $hits;
                $kinds[(string)$row['kind']] = ($kinds[(string)$row['kind']] ?? 0) + $hits;
            }
        }

        $previous = $botQuery($previousFrom, $previousTo)
            ->select(['bot', 'fake' => new Expression('CASE WHEN [[verdict]] = :fake THEN 1 ELSE 0 END', [':fake' => BotVerifier::FAKE]), 'hits' => 'SUM([[hits]])'])
            ->groupBy(['bot', 'fake'])
            ->all();
        foreach ($previous as $row) {
            $token = (string)$row['bot'];
            if (!isset($byBot[$token])) {
                continue;
            }
            if ((int)$row['fake'] === 1) {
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
            ->orderBy(['lastSeenAt' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(2000)
            ->all();
        foreach ($latest as $row) {
            $token = (string)$row['bot'];
            $key = $row['verdict'] === BotVerifier::FAKE ? 'fakeLastPath' : 'lastPath';
            if (isset($byBot[$token]) && $byBot[$token][$key] === null) {
                $byBot[$token][$key] = $row['lastPath'];
            }
        }

        // What robots.txt tells each crawler.
        $site = $siteId !== null ? Craft::$app->getSites()->getSiteById($siteId) : null;
        $crawl = Plugin::getInstance()->getCrawl();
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
        $perDay = $botQuery($from, $to)->andWhere(['not', ['verdict' => BotVerifier::FAKE]])->select(['day', 'bot', 'hits' => 'SUM([[hits]])'])->groupBy(['day', 'bot'])->all();
        foreach ($perDay as $row) {
            $day = substr((string)$row['day'], 0, 10);
            $bot = $byBot[(string)$row['bot']]['bot'] ?? null;
            if ($bot instanceof Bot && isset($daily[$day])) {
                $daily[$day][$bot->purpose === BotPurpose::Search ? 'search' : 'ai'] += (int)$row['hits'];
            }
        }
        $referralsPerDay = $referralQuery($from, $to)->select(['day', 'hits' => 'SUM([[hits]])'])->groupBy(['day'])->all();
        foreach ($referralsPerDay as $row) {
            $day = substr((string)$row['day'], 0, 10);
            if (isset($daily[$day])) {
                $daily[$day]['referrals'] += (int)$row['hits'];
            }
        }
        $daily = array_values($daily);

        // Visits from AI assistants ----------------------------------------------
        $current = $referralQuery($from, $to)->select(['source', 'hits' => 'SUM([[hits]])'])->groupBy(['source'])->pairs();
        $before = $referralQuery($previousFrom, $previousTo)->select(['source', 'hits' => 'SUM([[hits]])'])->groupBy(['source'])->pairs();
        $sources = [];
        foreach (array_unique([...array_keys($current), ...array_keys($before)]) as $source) {
            $sources[] = ['source' => (string)$source, 'hits' => (int)($current[$source] ?? 0), 'previous' => (int)($before[$source] ?? 0)];
            $totals['referrals'] += (int)($current[$source] ?? 0);
            $totals['referralsPrevious'] += (int)($before[$source] ?? 0);
        }
        usort($sources, static fn(array $a, array $b): int => [$b['hits'], $b['previous'], $a['source']] <=> [$a['hits'], $a['previous'], $b['source']]);

        $top = $referralQuery($from, $to)
            ->select(['uriHash', 'uri' => 'MAX([[uri]])', 'hits' => 'SUM([[hits]])'])
            ->groupBy(['uriHash'])
            ->orderBy(['hits' => SORT_DESC, 'uri' => SORT_ASC])
            ->limit(self::TOP_PAGES)
            ->all();
        $pages = [];
        foreach ($top as $row) {
            $pages[(string)$row['uriHash']] = ['uri' => (string)$row['uri'], 'hits' => (int)$row['hits'], 'sources' => []];
        }
        if ($pages !== []) {
            $pageSources = $referralQuery($from, $to)
                ->select(['uriHash', 'source', 'hits' => 'SUM([[hits]])'])
                ->andWhere(['uriHash' => array_keys($pages)])
                ->groupBy(['uriHash', 'source'])
                ->orderBy(['hits' => SORT_DESC, 'source' => SORT_ASC])
                ->all();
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
        $verification = Plugin::getInstance()->getBotVerification();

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

        return (int)(new Query())
            ->from(Table::BOT_HITS)
            ->where(['kind' => $kind->value])
            ->andWhere(['>=', 'day', self::day((new DateTime())->modify('-' . ($days - 1) . ' days'))])
            ->andFilterWhere(['siteId' => $siteId])
            ->sum('[[hits]]');
    }

    /** The site's calendar day for a moment, in Craft's system time zone. */
    public static function day(DateTime $at): string
    {
        return (clone $at)->setTimezone(new DateTimeZone(Craft::$app->getTimeZone()))->format('Y-m-d');
    }
}
