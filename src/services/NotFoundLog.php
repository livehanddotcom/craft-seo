<?php

namespace livehand\seo\services;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\UrlHelper;
use craft\web\Request;
use craft\web\Response;
use DateTime;
use livehand\seo\db\Table;
use livehand\seo\engine\NotFound\Candidate;
use livehand\seo\engine\NotFound\CrawlerDetector;
use livehand\seo\engine\NotFound\ProbeFilter;
use livehand\seo\engine\NotFound\Referrer;
use livehand\seo\engine\NotFound\Suggestion;
use livehand\seo\engine\NotFound\SuggestionFinder;
use livehand\seo\engine\Redirect\PatternMatcher;
use livehand\seo\engine\Redirect\RedirectPath;
use livehand\seo\Feature;
use livehand\seo\Plugin;
use Throwable;
use yii\base\Component;
use yii\base\Event;
use yii\db\Expression;
use yii\web\HttpException;
use livehand\seo\helpers\Batches;
use livehand\seo\helpers\Dates;
use livehand\seo\helpers\HttpTransport;
use livehand\seo\helpers\LivePages;

/**
 * The 404 log: addresses on the site that ended in "Page not found".
 *
 * A request is logged only if the response that was actually sent is a
 * 404, so anything that answers later in Craft's 404 handling (our
 * redirects, config/redirects.php, another redirect plugin, a 410) is
 * never recorded. One upsert per 404; nothing at all for pages that exist.
 *
 * Stored per address and site: hit counts (and how many were crawlers),
 * first and last request, the last referring page without its query string,
 * and the last crawler's name. Never IP addresses or user agents.
 */
class NotFoundLog extends Component
{
    public const PAGE_SIZE = 50;

    /** How many slugs are compared with a missing address: those right before and after its own, and those from each of its words on. */
    private const NEIGHBORS = 30;
    private const PER_WORD = 10;

    /** Candidate pages fetched per 404 for suggestions, at most: many can share a slug. */
    private const CANDIDATES = 1000;

    /** For this long, a full log isn't asked again whether it has room (seconds). */
    private const FULL_SECONDS = 15;

    private bool $watching = false;

    /** @var array<int, array{title: string, uris: array<int, string>}> live addresses of elements being deleted, by element ID */
    private array $deleting = [];

    public function isLogging(): bool
    {
        $plugin = Plugin::getInstance();

        return $plugin->getSettings()->notFoundLog && $plugin->hasFeature(Feature::NotFoundLog);
    }

    /**
     * Called as Craft starts handling an exception. If it's a 404 on a page
     * request, logs the request once the response is sent, if that response
     * is still a 404.
     */
    public function watch(Throwable $exception): void
    {
        $request = Craft::$app->getRequest();
        $response = Craft::$app->getResponse();
        if ($this->watching || !self::isPageNotFound($exception) || !$this->isLogging()
            || !$request instanceof Request || !$response instanceof Response) {
            return;
        }

        $this->watching = true;
        $path = $request->getPathInfo();
        $siteId = (int)Craft::$app->getSites()->getCurrentSite()->id;
        $referrer = $request->getReferrer();
        if ($referrer !== null && self::fromControlPanel($referrer)) {
            // A link followed from the control panel (a preview, a sitemap
            // file, a page someone is checking) isn't a broken link visitors meet.
            return;
        }
        $userAgent = $request->getUserAgent();
        if (HttpTransport::isOwnCheck($userAgent)) {
            // The Doctor checking links: a broken one is reported there, not as visitor traffic.
            return;
        }
        $response->on(Response::EVENT_AFTER_SEND, function(Event $event) use ($path, $siteId, $referrer, $userAgent): void {
            $sent = $event->sender;
            if ($sent instanceof Response && $sent->getStatusCode() === 404) {
                $this->record($path, $siteId, $referrer, $userAgent);
            }
        });
    }

    /** Whether somebody asked for a page of the site, and Craft is about to answer that there's none. */
    public static function isPageNotFound(Throwable $exception): bool
    {
        $notFound = $exception instanceof HttpException ? $exception : $exception->getPrevious();
        $request = Craft::$app->getRequest();

        return $notFound instanceof HttpException && $notFound->statusCode === 404
            && $request instanceof Request && $request->getIsSiteRequest() && !$request->getIsActionRequest()
            && !$request->getIsPreview() && in_array($request->getMethod(), ['GET', 'HEAD'], true);
    }

    /** Whether the referrer is a control panel page on this install. */
    public static function fromControlPanel(string $referrer): bool
    {
        $cp = parse_url(UrlHelper::cpUrl());
        $ref = parse_url($referrer);
        if (!is_array($cp) || !is_array($ref) || !isset($cp['host'], $ref['host']) || strcasecmp($cp['host'], $ref['host']) !== 0) {
            return false;
        }
        $cpPath = rtrim($cp['path'] ?? '', '/') . '/';

        return str_starts_with(rtrim($ref['path'] ?? '', '/') . '/', $cpPath);
    }

    private static function maxRows(): int
    {
        return max(100, Plugin::getInstance()->getSettings()->notFoundMaxRows);
    }

    private static function fullKey(): string
    {
        return 'livehand-seo:404-full:' . self::maxRows();
    }

    /**
     * Adds an address to the log, unless it's full. One request at a time,
     * or several at the same moment would each see room for one more.
     * Addresses already in the log never wait for this.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $update
     */
    private function admit(array $values, array $update): bool
    {
        $cache = Craft::$app->getCache();
        if ($cache->exists(self::fullKey())) {
            return false;
        }
        $db = Craft::$app->getDb();
        // On a busy database, leaving one out is better than waiting long.
        $timeout = null;
        if ($db->getIsMysql()) {
            $timeout = (int)$db->createCommand('SELECT @@SESSION.innodb_lock_wait_timeout')->queryScalar();
            $db->createCommand('SET SESSION innodb_lock_wait_timeout = 1')->execute();
        }
        // Inside a transaction, PostgreSQL would keep the new limit until its end.
        $outer = $timeout === null && $db->getTransaction() !== null ? (string)$db->createCommand('SHOW lock_timeout')->queryScalar() : null;
        try {
            $isAdded = $db->transaction(static function() use ($db, $cache, $timeout, $values, $update): bool {
                if ($timeout === null) {
                    $db->createCommand("SET LOCAL lock_timeout = '1s'")->execute();
                }
                // The plugin's own row is always there to lock.
                $db->createCommand('SELECT [[id]] FROM ' . CraftTable::PLUGINS . ' WHERE [[handle]] = :handle FOR UPDATE', ['handle' => 'livehand-seo'])->queryScalar();
                $isFull = (int)(new Query())->from(Table::NOT_FOUND)->count() >= self::maxRows();
                if (!$isFull) {
                    Db::upsert(Table::NOT_FOUND, $values, $update);

                    return true;
                }
                $cache->set(self::fullKey(), true, self::FULL_SECONDS);

                // Another request may have added this address in the meantime.
                return Db::update(Table::NOT_FOUND, $update, ['siteId' => $values['siteId'], 'uriHash' => $values['uriHash']]) > 0;
            });
            if ($outer !== null) {
                $db->createCommand('SET LOCAL lock_timeout = ' . $db->quoteValue($outer))->execute();
            }

            return $isAdded;
        } finally {
            if ($timeout !== null) {
                $db->createCommand('SET SESSION innodb_lock_wait_timeout = ' . $timeout)->execute();
            }
        }
    }

    /** Logs one 404. Never throws: logging must not break the 404 page. */
    public function record(string $path, int $siteId, ?string $referrer = null, ?string $userAgent = null): bool
    {
        try {
            $source = RedirectPath::normalize($path);
            if ($source === '' || RedirectPath::sourceError($source) !== null) {
                return false;
            }
            if (Plugin::getInstance()->getSettings()->notFoundIgnoreProbes && ProbeFilter::isProbe($source)) {
                return false;
            }
            $bot = CrawlerDetector::detect($userAgent);
            $this->countDay($siteId, $bot !== null);
            $referrer = Referrer::clean($referrer);
            $now = Db::prepareDateForDb(new DateTime());

            // The table named: in PostgreSQL's ON CONFLICT … DO UPDATE a bare
            // column is ambiguous (the existing row or EXCLUDED).
            $update = [
                'hitCount' => new Expression(Table::NOT_FOUND . '.[[hitCount]] + 1'),
                'lastSeenAt' => $now,
            ];
            if ($bot !== null) {
                $update['botHits'] = new Expression(Table::NOT_FOUND . '.[[botHits]] + 1');
                $update['lastBot'] = $bot;
            }
            if ($referrer !== null) {
                $update['lastReferrer'] = $referrer;
            }
            // Full (notFoundMaxRows): only addresses already logged are
            // counted, so a burst of made-up addresses can't grow the table
            // between garbage collections.
            $uriHash = RedirectPath::hash($source);
            if (Db::update(Table::NOT_FOUND, $update, ['siteId' => $siteId, 'uriHash' => $uriHash]) > 0) {
                return true;
            }

            return $this->admit([
                'siteId' => $siteId,
                'uriHash' => $uriHash,
                'uri' => $source,
                'lastReferrer' => $referrer,
                'hitCount' => 1,
                'botHits' => $bot !== null ? 1 : 0,
                'lastBot' => $bot,
                'firstSeenAt' => $now,
                'lastSeenAt' => $now,
                'ignored' => false,
            ], $update);
        } catch (Throwable $e) {
            Craft::warning('Couldn’t log a 404: ' . $e->getMessage(), __METHOD__);

            return false;
        }
    }

    // Keeping the log current ------------------------------------------------

    /**
     * Removes 404s that now have an answer: a redirect from these addresses
     * (for one site, or all sites when $siteId is null) or a page there.
     *
     * @param list<string> $sources
     */
    public function forget(array $sources, ?int $siteId): int
    {
        $hashes = array_values(array_unique(array_map(
            static fn(string $source): string => RedirectPath::hash($source),
            array_filter($sources, static fn(string $source): bool => RedirectPath::normalize($source) !== ''),
        )));
        if ($hashes === []) {
            return 0;
        }
        $removed = 0;
        foreach (array_chunk($hashes, 500) as $chunk) {
            $condition = ['uriHash' => $chunk];
            if ($siteId !== null) {
                $condition['siteId'] = $siteId;
            }
            $removed += Db::delete(Table::NOT_FOUND, $condition);
        }

        return $removed;
    }

    /**
     * Removes 404s a pattern redirect now answers: the logged addresses of
     * the site (or every site) checked against the patterns. The log is
     * capped (notFoundMaxRows), so this stays a bounded scan.
     */
    public function forgetAnsweredBy(PatternMatcher $patterns, ?int $siteId): int
    {
        if ($patterns->isEmpty()) {
            return 0;
        }
        $query = (new Query())->select(['id', 'uri', 'siteId'])->from(Table::NOT_FOUND);
        if ($siteId !== null) {
            $query->where(['siteId' => $siteId]);
        }
        $ids = [];
        foreach (Batches::rows($query) as $row) {
            /** @var array{id: int|string, uri: string, siteId: int|string} $row */
            if ($patterns->find((string)$row['uri'], (string)$row['siteId']) !== null) {
                $ids[] = (int)$row['id'];
            }
        }
        $removed = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $removed += Db::delete(Table::NOT_FOUND, ['id' => $chunk]);
        }

        return $removed;
    }

    /** A page now answers at this element's address. */
    public function afterElementUri(ElementInterface $element): void
    {
        if (!$element instanceof Element || $element->resaving || $element->siteId === null || !$element::hasUris()
            || ElementHelper::isDraftOrRevision($element) || !$element->getIsCanonical()
            || $element->uri === null || $element->uri === '' || strpbrk($element->uri, '?#') !== false
            || !$element->enabled || !$element->getEnabledForSite()) {
            return;
        }
        try {
            $this->forget([$element->uri], (int)$element->siteId);
        } catch (Throwable $e) {
            Craft::warning('Couldn’t update the 404 log: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Before a page is deleted: remember where it was live, in each site or
     * the one it's deleted from. (After the delete, the database no longer
     * says.)
     */
    public function beforeElementDelete(ElementInterface $element, ?int $siteId = null): void
    {
        if (!$element instanceof Element || $element->id === null || $element->trashed || !$element::hasUris()
            || ElementHelper::isDraftOrRevision($element) || !$element->getIsCanonical() || !$this->isLogging()) {
            return;
        }
        try {
            $bySite = [];
            foreach (LivePages::addresses($element, $siteId) as $pageSiteId => $address) {
                if ($address['isLive'] && $address['uri'] !== Element::HOMEPAGE_URI) {
                    $bySite[$pageSiteId] = $address['uri'];
                }
            }
            if ($bySite !== []) {
                $this->deleting[(int)$element->id] = ['title' => mb_substr((string)$element->title, 0, 255), 'uris' => $bySite];
            }
        } catch (Throwable $e) {
            Craft::warning('Couldn’t read a deleted page’s addresses: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * After a page is deleted: its addresses go into the log right away,
     * named after the page, so they can be redirected before anyone hits
     * them. Addresses which something else answers are left out.
     */
    public function afterElementDelete(ElementInterface $element): void
    {
        $pending = $element->id !== null ? ($this->deleting[(int)$element->id] ?? null) : null;
        if ($pending === null) {
            return;
        }
        unset($this->deleting[(int)$element->id]);
        try {
            $redirects = Plugin::getInstance()->getRedirects();
            $now = Db::prepareDateForDb(new DateTime());
            foreach ($pending['uris'] as $siteId => $uri) {
                $source = RedirectPath::normalize($uri);
                if ($source === '' || LivePages::at($uri, $siteId) !== null || ($redirects->isServing() && $redirects->match($source, $siteId) !== null)) {
                    continue;
                }
                $uriHash = RedirectPath::hash($source);
                $deleted = [
                    'lastSeenAt' => $now,
                    'ignored' => false,
                    'deletedElementId' => (int)$element->id,
                    'deletedTitle' => $pending['title'],
                ];
                if (Db::update(Table::NOT_FOUND, $deleted, ['siteId' => $siteId, 'uriHash' => $uriHash]) === 0) {
                    $this->admit($deleted + [
                        'siteId' => $siteId,
                        'uriHash' => $uriHash,
                        'uri' => $source,
                        'hitCount' => 0,
                        'botHits' => 0,
                        'firstSeenAt' => $now,
                    ], $deleted);
                }
            }
        } catch (Throwable $e) {
            Craft::warning('Couldn’t add a deleted page to the 404 log: ' . $e->getMessage(), __METHOD__);
        }
    }

    /** A restored page answers at its addresses again. */
    public function afterElementRestore(ElementInterface $element): void
    {
        if ($element->id === null) {
            return;
        }
        try {
            Db::delete(Table::NOT_FOUND, ['deletedElementId' => (int)$element->id]);
        } catch (Throwable $e) {
            Craft::warning('Couldn’t update the 404 log: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Forgets 404s not requested within the retention period, then the
     * least recently requested beyond the row limit. Runs with Craft's
     * garbage collection.
     */
    public function prune(): int
    {
        $settings = Plugin::getInstance()->getSettings();
        $cutoff = (new DateTime())->modify('-' . max(1, $settings->notFoundRetentionDays) . ' days');
        $removed = Db::delete(Table::NOT_FOUND, ['<', 'lastSeenAt', Db::prepareDateForDb($cutoff)]);
        $today = new DateTime('now', new \DateTimeZone(Craft::$app->getTimeZone()));
        Db::delete(Table::NOT_FOUND_DAILY, ['<', 'day', $today->modify('-' . (self::DAILY_DAYS - 1) . ' days')->format('Y-m-d')]);

        $over = (int)(new Query())->from(Table::NOT_FOUND)->count() - self::maxRows();
        if ($over > 0) {
            // Ignored 404s count too: they're remembered so they stay ignored.
            $oldest = (new Query())->select('id')->from(Table::NOT_FOUND)->orderBy(['lastSeenAt' => SORT_ASC, 'id' => SORT_ASC])->limit($over)->column();
            foreach (array_chunk($oldest, 500) as $chunk) {
                $removed += Db::delete(Table::NOT_FOUND, ['id' => $chunk]);
            }
        }
        Craft::$app->getCache()->delete(self::fullKey());

        return $removed;
    }

    /** Days of daily counts kept (the chart shows the last CHART_DAYS). */
    public const DAILY_DAYS = 90;

    public const CHART_DAYS = 30;

    /**
     * Adds a 404 to its site's count for today (Craft's time zone): every
     * one, whether or not its address is kept in the log.
     */
    private function countDay(int $siteId, bool $bot): void
    {
        $day = (new DateTime('now', new \DateTimeZone(Craft::$app->getTimeZone())))->format('Y-m-d');
        Db::upsert(Table::NOT_FOUND_DAILY, [
            'siteId' => $siteId,
            'day' => $day,
            'hits' => 1,
            'botHits' => $bot ? 1 : 0,
        ], [
            'hits' => new Expression(Table::NOT_FOUND_DAILY . '.[[hits]] + 1'),
            'botHits' => new Expression(Table::NOT_FOUND_DAILY . '.[[botHits]] + ' . ($bot ? 1 : 0)),
        ]);
    }

    /**
     * 404s per day for the last $days days (today last), for one site or
     * all, with days that had none as zero.
     *
     * @return list<array{day: string, hits: int, botHits: int}>
     */
    public function daily(?int $siteId = null, int $days = self::CHART_DAYS): array
    {
        $today = new DateTime('now', new \DateTimeZone(Craft::$app->getTimeZone()));
        $first = (clone $today)->modify('-' . max(0, $days - 1) . ' days')->format('Y-m-d');
        $counts = (new Query())
            ->select(['day', 'hits' => 'SUM([[hits]])', 'botHits' => 'SUM([[botHits]])'])
            ->from(Table::NOT_FOUND_DAILY)
            ->where(['>=', 'day', $first])
            ->andFilterWhere(['siteId' => $siteId])
            ->groupBy(['day'])
            ->indexBy(static fn(array $row): string => substr((string)$row['day'], 0, 10))
            ->all();
        $daily = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = (clone $today)->modify("-{$i} days")->format('Y-m-d');
            $daily[] = ['day' => $day, 'hits' => (int)($counts[$day]['hits'] ?? 0), 'botHits' => (int)($counts[$day]['botHits'] ?? 0)];
        }

        return $daily;
    }

    /**
     * The log as CSV: one site or all, the addresses to fix or the ignored ones.
     */
    public function exportCsv(?int $siteId, bool $ignored): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['address', 'site', 'requests', 'from crawlers', 'last crawler', 'first seen', 'last seen', 'last referrer', 'ignored'], ',', '"', '');
        $query = (new Query())->from(Table::NOT_FOUND)->where(['ignored' => $ignored])->andFilterWhere(['siteId' => $siteId])
            ->orderBy(['hitCount' => SORT_DESC, 'id' => SORT_ASC]);
        $sites = Craft::$app->getSites();
        foreach ($query->batch(500) as $rows) {
            foreach ($rows as $row) {
                fputcsv($out, [
                    '/' . ltrim((string)$row['uri'], '/'),
                    (string)$sites->getSiteById((int)$row['siteId'], true)?->handle,
                    (int)$row['hitCount'],
                    (int)$row['botHits'],
                    (string)$row['lastBot'],
                    Dates::local($row['firstSeenAt'])?->format(\DateTimeInterface::ATOM),
                    Dates::local($row['lastSeenAt'])?->format(\DateTimeInterface::ATOM),
                    (string)$row['lastReferrer'],
                    (bool)$row['ignored'] ? 'yes' : 'no',
                ], ',', '"', '');
            }
        }
        rewind($out);
        $csv = (string)stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    // The CP screen ----------------------------------------------------------

    /**
     * @param array{siteId?: int|null, ignored?: bool, sort?: string, page?: int} $filters
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function list(array $filters = []): array
    {
        $query = (new Query())
            ->from(Table::NOT_FOUND)
            ->where(['ignored' => (bool)($filters['ignored'] ?? false)]);
        if (($filters['siteId'] ?? null) !== null) {
            $query->andWhere(['siteId' => (int)$filters['siteId']]);
        }
        $total = (int)$query->count();
        $order = match ($filters['sort'] ?? 'hits') {
            'recent' => ['lastSeenAt' => SORT_DESC, 'id' => SORT_DESC],
            'new' => ['firstSeenAt' => SORT_DESC, 'id' => SORT_DESC],
            default => ['hitCount' => SORT_DESC, 'lastSeenAt' => SORT_DESC, 'id' => SORT_DESC],
        };
        $page = max(1, (int)($filters['page'] ?? 1));
        /** @var list<array<string, mixed>> $rows */
        $rows = $query->orderBy($order)->offset(($page - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE)->all();

        return ['rows' => $rows, 'total' => $total];
    }

    /** Addresses to fix (or ignored ones), in one site or all of them. */
    public function count(bool $ignored = false, ?int $siteId = null): int
    {
        return (int)(new Query())
            ->from(Table::NOT_FOUND)
            ->where(['ignored' => $ignored])
            ->andFilterWhere(['siteId' => $siteId])
            ->count();
    }

    /** @return array<string, mixed>|null */
    public function getRow(int $id): ?array
    {
        $row = (new Query())->from(Table::NOT_FOUND)->where(['id' => $id])->one();

        return is_array($row) ? $row : null;
    }

    /** @param list<int> $ids */
    public function setIgnored(array $ids, bool $ignored): int
    {
        return $ids === [] ? 0 : Db::update(Table::NOT_FOUND, ['ignored' => $ignored], ['id' => $ids]);
    }

    /**
     * Answers these 404s with 410 Gone: search engines drop the address
     * sooner than for a 404. Saving the redirect removes them from the log.
     *
     * @param list<int> $ids
     */
    public function markGone(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }
        $redirects = Plugin::getInstance()->getRedirects();
        $count = 0;
        foreach ((new Query())->select(['uri', 'siteId'])->from(Table::NOT_FOUND)->where(['id' => $ids])->all() as $row) {
            $errors = $redirects->saveManual(['source' => (string)$row['uri'], 'siteId' => (int)$row['siteId'], 'statusCode' => 410]);
            if ($errors === []) {
                $count++;
            }
        }

        return $count;
    }

    /** @param list<int> $ids */
    public function delete(array $ids): int
    {
        $removed = $ids === [] ? 0 : Db::delete(Table::NOT_FOUND, ['id' => $ids]);
        Craft::$app->getCache()->delete(self::fullKey());

        return $removed;
    }

    /** Removes every 404 that isn't ignored (for one site, or all). */
    public function clear(?int $siteId = null): int
    {
        $condition = ['ignored' => false];
        if ($siteId !== null) {
            $condition['siteId'] = $siteId;
        }
        $removed = Db::delete(Table::NOT_FOUND, $condition);
        Craft::$app->getCache()->delete(self::fullKey());

        return $removed;
    }

    /**
     * Pages a missing address could redirect to, best first.
     *
     * @return list<Suggestion>
     */
    public function suggestions(string $uri, int $siteId, int $limit = 3): array
    {
        $terms = SuggestionFinder::searchTerms($uri);
        if ($terms === null) {
            return [];
        }
        // First the slugs. Craft's index has them in order, so every part stops
        // at its own limit, however many pages there are.
        $slugs = static fn(string $operator, string $slug, int $limit): array => (new Query())
            ->select(['slug'])
            ->distinct()
            ->from(CraftTable::ELEMENTS_SITES)
            ->where(['siteId' => $siteId])
            ->andWhere([$operator, 'slug', $slug])
            ->orderBy(['slug' => $operator === '<' ? SORT_DESC : SORT_ASC])
            ->limit($limit)
            ->column();
        $near = [...$slugs('>=', $terms['slug'], self::NEIGHBORS), ...$slugs('<', $terms['slug'], self::NEIGHBORS)];
        foreach ($terms['words'] as $word) {
            array_push($near, ...$slugs('>=', $word, self::PER_WORD));
        }
        $address = Craft::$app->getDb()->getIsMysql() ? 'es.uri' : 'lower([[es.uri]])';
        $match = ['or', [$address => [$terms['path'], ...$terms['parents']]], ['es.slug' => array_values(array_unique($near))]];

        $rows = (new Query())
            ->select(['es.elementId', 'es.siteId', 'es.uri', 'es.title', 'e.type'])
            ->from(['es' => CraftTable::ELEMENTS_SITES])
            ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[es.elementId]]')
            ->where([
                'es.siteId' => $siteId,
                'es.enabled' => true,
                'e.enabled' => true,
                'e.archived' => false,
                'e.dateDeleted' => null,
                'e.draftId' => null,
                'e.revisionId' => null,
            ])
            ->andWhere(['not', ['es.uri' => null]])
            ->andWhere(['not', ['es.uri' => '__home__']])
            ->andWhere($match)
            ->limit(self::CANDIDATES)
            ->all();

        $candidates = array_map(
            static fn(array $row): Candidate => new Candidate((string)$row['uri'], (string)($row['title'] ?? ''), (string)$row['elementId']),
            LivePages::filter($rows),
        );

        return SuggestionFinder::rank($uri, $candidates, $limit);
    }
}
