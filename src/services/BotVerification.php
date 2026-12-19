<?php

namespace livehand\seo\services;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\web\Request;
use DateTime;
use livehand\seo\db\Table;
use livehand\seo\engine\Analytics\RequestKind;
use livehand\seo\engine\Crawl\Bot;
use livehand\seo\engine\Crawl\BotRegistry;
use livehand\seo\engine\Crawl\BotVerifier;
use livehand\seo\engine\Crawl\DnsResolver;
use livehand\seo\Feature;
use livehand\seo\helpers\SystemDns;
use livehand\seo\jobs\VerifyBots;
use livehand\seo\Plugin;
use Throwable;
use yii\caching\TagDependency;
use yii\base\Component;
use yii\db\Expression;

/**
 * Checks that requests claiming to be Googlebot, Bingbot or Applebot come
 * from Google, Microsoft or Apple (engine BotVerifier), so AI traffic can
 * show real crawls and flag the fakes.
 *
 * A request never waits for DNS. When its address's verdict is known, the
 * request is counted with it (AiTraffic::recordBot()). Otherwise it's set
 * aside in BOT_PENDING, the address is queued in BOT_CHECKS, and a
 * VerifyBots job looks it up; the requests set aside are then folded into
 * the daily counts with the verdict.
 *
 * Addresses are cleared once checked. Crawler and control panel requests
 * and garbage collection clean up leftovers regularly. Only a keyed hash
 * (HMAC with Craft's security key) stays with the verdict, for a week
 * when verified and a day otherwise.
 */
class BotVerification extends Component
{
    public const PENDING = 'pending';

    /** How long a verdict stands before the address is checked again, in days. */
    public const VERIFIED_DAYS = 7;
    public const OTHER_DAYS = 1;

    /** Addresses waiting to be checked, at most; past this, requests are counted unchecked. */
    public const MAX_PENDING = 500;

    /** Addresses one job checks. */
    public const BATCH = 50;

    /** DNS failures before an address is given up on (counted unchecked). */
    public const MAX_TRIES = 3;

    private const QUEUED_KEY = 'livehandSeo:verifyBotsQueued';

    /** Cached verdicts (see verdictFor()), all dropped by clear(). */
    private const VERDICT_CACHE = 'livehandSeo:botVerdict:';
    private const VERDICT_CACHE_SECONDS = 600;
    private const PROXY_KEY = 'livehandSeo:botProxy:';

    /** Replaces the server's DNS (tests). */
    public ?DnsResolver $resolver = null;

    public function isEnabled(): bool
    {
        $plugin = Plugin::getInstance();

        return $plugin->getSettings()->verifyBots
            && $plugin->hasFeature(Feature::VerifiedBotLog)
            && $plugin->getAiTraffic()->isCounting();
    }

    /**
     * The verdict to count a crawler request with now, or null when it was
     * set aside until its address is checked.
     */
    public function verdictFor(Bot $bot, ?string $ip, int $siteId, string $path, int $status, ?DateTime $at = null): ?string
    {
        if (!BotVerifier::canVerify($bot)) {
            return BotVerifier::UNCHECKED;
        }
        $ip = BotVerifier::normalizeIp((string)$ip);
        if ($ip === null) {
            return BotVerifier::UNCHECKED;
        }
        $at ??= new DateTime();
        $hash = $this->ipHash($ip);
        // A crawler fetches many pages from one address: its verdict is
        // read from the cache for a while, not the database each time.
        $cacheKey = self::VERDICT_CACHE . $bot->token . ':' . $hash;
        $cached = Craft::$app->getCache()->get($cacheKey);
        if (is_string($cached)) {
            return $cached;
        }
        $row = (new Query())
            ->select(['verdict', 'checkedAt'])
            ->from(Table::BOT_CHECKS)
            ->where(['ipHash' => $hash, 'bot' => $bot->token])
            ->one();
        if (is_array($row) && $row['verdict'] !== self::PENDING && !self::isStale((string)$row['verdict'], $row['checkedAt'], $at)) {
            Craft::$app->getCache()->set($cacheKey, (string)$row['verdict'], self::VERDICT_CACHE_SECONDS, new TagDependency(['tags' => [self::VERDICT_CACHE]]));

            return (string)$row['verdict'];
        }
        if (!is_array($row) || $row['verdict'] !== self::PENDING) {
            $waiting = (int)(new Query())->from(Table::BOT_CHECKS)->where(['verdict' => self::PENDING])->count();
            if ($waiting >= self::MAX_PENDING) {
                return BotVerifier::UNCHECKED;
            }
            Db::upsert(Table::BOT_CHECKS, [
                'ipHash' => $hash,
                'bot' => $bot->token,
                'ip' => $ip,
                'verdict' => self::PENDING,
                'tries' => 0,
                'checkedAt' => null,
                'startedAt' => Db::prepareDateForDb($at),
            ], [
                'ip' => $ip,
                'verdict' => self::PENDING,
                'tries' => 0,
                'checkedAt' => null,
                'startedAt' => Db::prepareDateForDb($at),
            ]);
            $this->queueJob();
        }
        $this->recordPending($siteId, $bot->token, $path, $status, $hash, $at);

        return null;
    }

    /**
     * Notes how the site sits behind proxies, for the AI traffic screen:
     * "untrusted" when requests carry forwarding headers Craft ignores
     * (every address is then the proxy's, so every crawler looks fake);
     * "any" when Craft believes them from anyone (trustedHosts "any"), so
     * a faker can claim a crawler's address in a header.
     */
    public function noteProxy(Request $request): void
    {
        $headers = $request->getHeaders();
        $forwarded = false;
        foreach (['X-Forwarded-For', 'Forwarded', 'CF-Connecting-IP', 'True-Client-IP', 'X-Real-IP'] as $name) {
            if ($headers->has($name)) {
                $forwarded = true;
                break;
            }
        }
        if (!$forwarded) {
            return;
        }
        if ($request->getUserIP() === $request->getRemoteIP()) {
            $kind = 'untrusted';
        } elseif (in_array('any', Craft::$app->getConfig()->getGeneral()->trustedHosts, true)) {
            $kind = 'any';
        } else {
            return;
        }
        $cache = Craft::$app->getCache();
        if (!$cache->exists(self::PROXY_KEY . $kind)) {
            $cache->set(self::PROXY_KEY . $kind, true, 7 * 86400);
        }
    }

    /** @return list<string> the proxy notes seen in the last week: "untrusted", "any" */
    public function proxyNotes(): array
    {
        $cache = Craft::$app->getCache();

        return array_values(array_filter(['untrusted', 'any'], static fn(string $kind): bool => (bool)$cache->get(self::PROXY_KEY . $kind)));
    }

    /**
     * Checks the next addresses waiting, then folds the requests set aside
     * for them into the daily counts. Returns whether more are waiting.
     */
    public function run(): bool
    {
        Craft::$app->getCache()->delete(self::QUEUED_KEY);
        $rows = (new Query())
            ->select(['id', 'bot', 'ip', 'tries'])
            ->from(Table::BOT_CHECKS)
            ->where(['verdict' => self::PENDING])
            ->orderBy(['id' => SORT_ASC])
            ->limit(self::BATCH)
            ->all();
        $verifier = new BotVerifier($this->resolver ?? new SystemDns());
        $now = Db::prepareDateForDb(new DateTime());
        foreach ($rows as $row) {
            $bot = BotRegistry::find((string)$row['bot']);
            try {
                $verdict = $bot !== null && is_string($row['ip']) ? $verifier->verify($bot, $row['ip']) : BotVerifier::UNCHECKED;
            } catch (Throwable $e) {
                Craft::warning('Couldn’t check a crawler’s address: ' . $e->getMessage(), __METHOD__);
                $verdict = null;
            }
            $tries = (int)$row['tries'] + ($verdict === null ? 1 : 0);
            if ($verdict === null && $tries < self::MAX_TRIES) {
                Db::update(Table::BOT_CHECKS, ['tries' => $tries], ['id' => $row['id']]);
                continue;
            }
            Db::update(Table::BOT_CHECKS, [
                'verdict' => $verdict ?? BotVerifier::UNCHECKED,
                'ip' => null,
                'tries' => $tries,
                'checkedAt' => $now,
                'startedAt' => null,
            ], ['id' => $row['id'], 'verdict' => self::PENDING]);
        }
        $this->fold();

        return (new Query())->from(Table::BOT_CHECKS)->where(['verdict' => self::PENDING])->exists();
    }

    /**
     * Moves requests set aside into the daily counts once their address has
     * a verdict (or its check was forgotten: then unchecked).
     */
    public function fold(): void
    {
        $traffic = Plugin::getInstance()->getAiTraffic();
        for ($round = 0; $round < 20; $round++) {
            $rows = (new Query())
                ->select(['p.id', 'p.siteId', 'p.day', 'p.bot', 'p.kind', 'p.statusClass', 'p.hits', 'p.lastPath', 'p.lastSeenAt', 'verdict' => 'c.verdict'])
                ->from(['p' => Table::BOT_PENDING])
                ->leftJoin(['c' => Table::BOT_CHECKS], '[[c.ipHash]] = [[p.ipHash]] AND [[c.bot]] = [[p.bot]]')
                ->where(['or', ['c.id' => null], ['not', ['c.verdict' => self::PENDING]]])
                ->orderBy(['p.id' => SORT_ASC])
                ->limit(500)
                ->all();
            foreach ($rows as $row) {
                // Only what was read: a request counted meanwhile waits for the next fold.
                if (Db::delete(Table::BOT_PENDING, ['id' => $row['id'], 'hits' => $row['hits']]) !== 1) {
                    continue;
                }
                $traffic->addHits(
                    (int)$row['siteId'],
                    substr((string)$row['day'], 0, 10),
                    (string)$row['bot'],
                    (string)$row['kind'],
                    (int)$row['statusClass'],
                    in_array($row['verdict'], BotVerifier::VERDICTS, true) ? (string)$row['verdict'] : BotVerifier::UNCHECKED,
                    (int)$row['hits'],
                    $row['lastPath'] !== null ? (string)$row['lastPath'] : null,
                    (string)$row['lastSeenAt'],
                );
            }
            if (count($rows) < 500) {
                return;
            }
        }
    }

    /**
     * Forgets verdicts past their time and addresses waiting more than a
     * day (their requests are counted unchecked). Run with Craft's garbage
     * collection and periodically on crawler and control panel requests.
     */
    public function prune(): void
    {
        $now = new DateTime();
        $verifiedCutoff = Db::prepareDateForDb((clone $now)->modify('-' . self::VERIFIED_DAYS . ' days'));
        $otherCutoff = Db::prepareDateForDb((clone $now)->modify('-' . self::OTHER_DAYS . ' days'));
        $this->abandonPending($otherCutoff);
        Db::delete(Table::BOT_CHECKS, ['or',
            ['and', ['verdict' => BotVerifier::VERIFIED], ['<', 'checkedAt', $verifiedCutoff]],
            ['and', ['verdict' => [BotVerifier::FAKE, BotVerifier::UNCHECKED]], ['<', 'checkedAt', $otherCutoff]],
        ]);
    }

    public function pruneIfDue(): void
    {
        if (Craft::$app->getCache()->add('livehandSeo:botCleanup', 1, 3600)) {
            $this->prune();
        }
    }

    /** On disable no job remains to remove addresses or count these visits. */
    public function abandonPending(?string $before = null): void
    {
        $where = ['verdict' => self::PENDING];
        if ($before !== null) {
            $where = ['and', $where, ['or', ['startedAt' => null], ['<', 'startedAt', $before]]];
        } else {
            Craft::$app->getCache()->delete(self::QUEUED_KEY);
        }
        Db::update(Table::BOT_CHECKS, [
            'verdict' => BotVerifier::UNCHECKED,
            'ip' => null,
            'startedAt' => null,
            'checkedAt' => Db::prepareDateForDb(new DateTime()),
        ], $where);
        $this->fold();
    }

    /** Removes requests set aside, for one site or all, and (for all) every check. */
    public function clear(?int $siteId = null): int
    {
        if ($siteId !== null) {
            return Db::delete(Table::BOT_PENDING, ['siteId' => $siteId]);
        }

        $this->forgetCachedVerdicts();

        return Db::delete(Table::BOT_PENDING) + Db::delete(Table::BOT_CHECKS);
    }

    /** Drops the verdicts verdictFor() cached (after changing checks directly, as tests do). */
    public function forgetCachedVerdicts(): void
    {
        TagDependency::invalidate(Craft::$app->getCache(), self::VERDICT_CACHE);
    }

    /** Requests set aside and not yet checked, for one site or all. */
    public function pendingHits(?int $siteId): int
    {
        return (int)(new Query())->from(Table::BOT_PENDING)->andFilterWhere(['siteId' => $siteId])->sum('[[hits]]');
    }

    /** The keyed hash an address is kept as. */
    public function ipHash(string $ip): string
    {
        return hash_hmac('sha256', $ip, (string)Craft::$app->getConfig()->getGeneral()->securityKey);
    }

    private function recordPending(int $siteId, string $bot, string $path, int $status, string $hash, DateTime $at): void
    {
        $now = Db::prepareDateForDb($at);
        $lastPath = mb_substr('/' . ltrim($path, '/'), 0, 255);
        Db::upsert(Table::BOT_PENDING, [
            'siteId' => $siteId,
            'day' => AiTraffic::day($at),
            'bot' => mb_substr($bot, 0, 64),
            'kind' => RequestKind::of($path)->value,
            'statusClass' => max(1, min(5, intdiv($status, 100))),
            'ipHash' => $hash,
            'hits' => 1,
            'lastPath' => $lastPath,
            'lastSeenAt' => $now,
        ], [
            'hits' => new Expression(Table::BOT_PENDING . '.[[hits]] + 1'),
            'lastPath' => $lastPath,
            'lastSeenAt' => $now,
        ]);
    }

    /** Queues one VerifyBots job, unless one is already waiting. */
    public function queueJob(int $delay = 0): void
    {
        $cache = Craft::$app->getCache();
        if (!$cache->add(self::QUEUED_KEY, true, 3600)) {
            return;
        }
        Craft::$app->getQueue()->delay($delay)->push(new VerifyBots());
    }

    private static function isStale(string $verdict, mixed $checkedAt, DateTime $at): bool
    {
        if (!is_string($checkedAt) || $checkedAt === '') {
            return true;
        }
        try {
            $checked = new DateTime($checkedAt, new \DateTimeZone('UTC'));
        } catch (Throwable) {
            return true;
        }
        $days = $verdict === BotVerifier::VERIFIED ? self::VERIFIED_DAYS : self::OTHER_DAYS;

        return $checked->modify('+' . $days . ' days') < $at;
    }
}
