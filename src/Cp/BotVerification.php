<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Feature;
use DateTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LiveHand\Seo\Plugin;
use Throwable;
use LiveHand\Seo\Engine\Analytics\RequestKind;
use LiveHand\Seo\Engine\Crawl\Bot;
use LiveHand\Seo\Engine\Crawl\BotRegistry;
use LiveHand\Seo\Engine\Crawl\BotVerifier;
use LiveHand\Seo\Engine\Crawl\DnsResolver;

final class BotVerification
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
        return Feature::VerifiedBotLog->enabled() && Plugin::settings()->verifyBots && app(AiTraffic::class)->isCounting();
    }

    /**
     * The verdict to count a crawler request with now, or null when it was
     * set aside until its address is checked.
     */
    public function verdictFor(Bot $bot, ?string $ip, int $siteId, string $path, int $status, ?DateTime $at = null): ?string
    {
        // Inline queue connections must never run DNS on a web request.
        if (in_array(config('queue.connections.'.config('queue.default').'.driver'), ['sync', 'deferred', 'background', 'null'], true)) {
            return BotVerifier::UNCHECKED;
        }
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
        $cacheKey = self::VERDICT_CACHE . Cache::get(self::VERDICT_CACHE.'generation', 'initial') . ':' . $bot->token . ':' . $hash;
        $cached = Cache::get($cacheKey);
        if (is_string($cached)) {
            return $cached;
        }
        $row = (array)DB::table('livehandseo_bot_checks')
            ->select(['verdict', 'checkedAt'])
            ->where(['ipHash' => $hash, 'bot' => $bot->token])
            ->first();
        if ($row !== [] && $row['verdict'] !== self::PENDING && !self::isStale((string)$row['verdict'], $row['checkedAt'], $at)) {
            Cache::put($cacheKey, (string)$row['verdict'], self::VERDICT_CACHE_SECONDS);

            return (string)$row['verdict'];
        }
        if ($row === [] || $row['verdict'] !== self::PENDING) {
            $waiting = (int)DB::table('livehandseo_bot_checks')->where(['verdict' => self::PENDING])->count();
            if ($waiting >= self::MAX_PENDING) {
                return BotVerifier::UNCHECKED;
            }
            TrafficRows::upsert('livehandseo_bot_checks', [
                'ipHash' => $hash,
                'bot' => $bot->token,
                'ip' => $ip,
                'verdict' => self::PENDING,
                'tries' => 0,
                'checkedAt' => null,
                'startedAt' => TrafficRows::utc($at),
            ], [
                'ip' => $ip,
                'verdict' => self::PENDING,
                'tries' => 0,
                'checkedAt' => null,
                'startedAt' => TrafficRows::utc($at),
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
     * "any" when Craft believes them from anyone (every address is a trusted
     * proxy), so a faker can claim a crawler's address in a header.
     */
    public function noteProxy(Request $request): void
    {
        $headers = $request->headers;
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
        if ($request->ip() === $request->server('REMOTE_ADDR')) {
            $kind = 'untrusted';
        } elseif (array_intersect(['0.0.0.0/0', '::/0'], $request::getTrustedProxies()) !== []) {
            $kind = 'any';
        } else {
            return;
        }
        $cache = Cache::store();
        if (!$cache->has(self::PROXY_KEY . $kind)) {
            $cache->put(self::PROXY_KEY . $kind, true, 7 * 86400);
        }
    }

    /** @return list<string> the proxy notes seen in the last week: "untrusted", "any" */
    public function proxyNotes(): array
    {
        $cache = Cache::store();

        return array_values(array_filter(['untrusted', 'any'], static fn(string $kind): bool => (bool)$cache->get(self::PROXY_KEY . $kind)));
    }

    /**
     * Checks the next addresses waiting, then folds the requests set aside
     * for them into the daily counts. Returns whether more are waiting.
     */
    public function run(): bool
    {
        Cache::forget(self::QUEUED_KEY);
        $rows = DB::table('livehandseo_bot_checks')
            ->select(['id', 'bot', 'ip', 'tries'])
            ->where(['verdict' => self::PENDING])
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get()->map(static fn ($row) => (array)$row)->all();
        $verifier = new BotVerifier($this->resolver ?? new SystemDns());
        $now = TrafficRows::utc(new DateTime());
        foreach ($rows as $row) {
            $bot = BotRegistry::find((string)$row['bot']);
            try {
                $verdict = $bot !== null && is_string($row['ip']) ? $verifier->verify($bot, $row['ip']) : BotVerifier::UNCHECKED;
            } catch (Throwable $e) {
                logger()->warning('Couldn’t check a crawler’s address: ' . $e->getMessage());
                $verdict = null;
            }
            $tries = (int)$row['tries'] + ($verdict === null ? 1 : 0);
            if ($verdict === null && $tries < self::MAX_TRIES) {
                DB::table('livehandseo_bot_checks')->where('id', $row['id'])->update(['tries' => $tries]);
                continue;
            }
            DB::table('livehandseo_bot_checks')->where(['id' => $row['id'], 'verdict' => self::PENDING])->update([
                'verdict' => $verdict ?? BotVerifier::UNCHECKED,
                'ip' => null,
                'tries' => $tries,
                'checkedAt' => $now,
                'startedAt' => null,
            ]);
        }
        $this->fold();

        return DB::table('livehandseo_bot_checks')->where(['verdict' => self::PENDING])->exists();
    }

    /**
     * Moves requests set aside into the daily counts once their address has
     * a verdict (or its check was forgotten: then unchecked).
     */
    public function fold(): void
    {
        $traffic = app(AiTraffic::class);
        for ($round = 0; $round < 20; $round++) {
            $rows = DB::table('livehandseo_bot_pending as p')
                ->select('p.*', 'c.verdict')
                ->leftJoin('livehandseo_bot_checks as c', fn ($join) => $join->on('c.ipHash','=','p.ipHash')->on('c.bot','=','p.bot'))
                ->where(fn ($q) => $q->whereNull('c.id')->orWhere('c.verdict','<>',self::PENDING))
                ->orderBy('p.id')->limit(500)->get()->map(static fn ($row) => (array)$row)->all();
            foreach ($rows as $row) {
                // Only what was read: a request counted meanwhile waits for the next fold.
                if (DB::table('livehandseo_bot_pending')->where(['id' => $row['id'], 'hits' => $row['hits']])->delete() !== 1) {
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
        $verifiedCutoff = TrafficRows::utc((clone $now)->modify('-' . self::VERIFIED_DAYS . ' days'));
        $otherCutoff = TrafficRows::utc((clone $now)->modify('-' . self::OTHER_DAYS . ' days'));
        $this->abandonPending($otherCutoff);
        DB::table('livehandseo_bot_checks')
            ->where(fn ($q) => $q->where('verdict', BotVerifier::VERIFIED)->where('checkedAt','<',$verifiedCutoff))
            ->orWhere(fn ($q) => $q->whereIn('verdict', [BotVerifier::FAKE, BotVerifier::UNCHECKED])->where('checkedAt','<',$otherCutoff))
            ->delete();
    }

    public function pruneIfDue(): void
    {
        if (Cache::add('livehandSeo:botCleanup', 1, 3600)) {
            $this->prune();
        }
    }

    /** On disable no job remains to remove addresses or count these visits. */
    public function abandonPending(?string $before = null): void
    {
        $query = DB::table('livehandseo_bot_checks')->where('verdict', self::PENDING);
        if ($before !== null) {
            $query->where(fn ($q) => $q->whereNull('startedAt')->orWhere('startedAt','<',$before));
        } else {
            Cache::forget(self::QUEUED_KEY);
        }
        $query->update([
            'verdict' => BotVerifier::UNCHECKED,
            'ip' => null,
            'startedAt' => null,
            'checkedAt' => TrafficRows::utc(new DateTime()),
        ]);
        $this->fold();
    }

    /** Removes requests set aside, for one site or all, and (for all) every check. */
    public function clear(?int $siteId = null): int
    {
        if ($siteId !== null) {
            return DB::table('livehandseo_bot_pending')->where('siteId',$siteId)->delete();
        }

        $this->forgetCachedVerdicts();

        return DB::table('livehandseo_bot_pending')->delete() + DB::table('livehandseo_bot_checks')->delete();
    }

    /** Drops the verdicts verdictFor() cached (after changing checks directly, as tests do). */
    public function forgetCachedVerdicts(): void
    {
        Cache::forever(self::VERDICT_CACHE.'generation', (string)\Illuminate\Support\Str::uuid());
    }

    /** Requests set aside and not yet checked, for one site or all. */
    public function pendingHits(int|array|null $siteId): int
    {
        return (int)DB::table('livehandseo_bot_pending')->when($siteId, fn ($q) => $q->whereIn('siteId',(array)$siteId))->sum('hits');
    }

    /** The keyed hash an address is kept as. */
    public function ipHash(string $ip): string
    {
        return hash_hmac('sha256', $ip, app('encrypter')->getKey());
    }

    private function recordPending(int $siteId, string $bot, string $path, int $status, string $hash, DateTime $at): void
    {
        $now = TrafficRows::utc($at);
        $lastPath = mb_substr('/' . ltrim($path, '/'), 0, 255);
        TrafficRows::upsert('livehandseo_bot_pending', [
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
            'hits' => TrafficRows::add('livehandseo_bot_pending', 1),
            'lastPath' => $lastPath,
            'lastSeenAt' => $now,
        ]);
    }

    /** Queues one VerifyBots job, unless one is already waiting. */
    public function queueJob(int $delay = 0): void
    {
        $cache = Cache::store();
        if (!$cache->add(self::QUEUED_KEY, true, 3600)) {
            return;
        }
        dispatch(new VerifyBots())->delay($delay);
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
