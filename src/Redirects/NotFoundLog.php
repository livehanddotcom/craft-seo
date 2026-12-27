<?php

declare(strict_types=1);

namespace LiveHand\Seo\Redirects;

use LiveHand\Seo\Cp\TrafficRows;
use LiveHand\Seo\Feature;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Url;
use DateTime;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LiveHand\Seo\Engine\NotFound\Candidate;
use LiveHand\Seo\Engine\NotFound\CrawlerDetector;
use LiveHand\Seo\Engine\NotFound\ProbeFilter;
use LiveHand\Seo\Engine\NotFound\Referrer;
use LiveHand\Seo\Engine\NotFound\SuggestionFinder;
use LiveHand\Seo\Engine\Redirect\PatternMatcher;
use LiveHand\Seo\Engine\Redirect\RedirectPath;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\FailSafe;
use LiveHand\Seo\Publishing\Pages;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class NotFoundLog
{
    use DetectsConcurrencyErrors;

    public const PAGE_SIZE = 50;
    /** How many slugs are compared with a missing address: those right before and after its own, and those from each of its words on. */
    private const NEIGHBORS = 30;
    private const PER_WORD = 10;
    /** Many pages can share a slug */
    private const CANDIDATES = 1000;
    private const LOG = 'livehandseo_404s';
    private const DAILY = 'livehandseo_404s_daily';

    public function isLogging(): bool
    {
        return Feature::NotFoundLog->enabled() && Plugin::settings()->notFoundLog;
    }

    /** @param Request $request As the browser sent it, with the site's prefix */
    public function watch(Request $request, Response $response, string $path, int $siteId): void
    {
        if (!$this->isLogging()) {
            return;
        }
        $referrer = $request->headers->get('referer');
        $agent = $request->userAgent();
        if (Redirects::ownCheck($agent) || ($referrer !== null && self::fromControlPanel($referrer))) {
            return;
        }
        // Laravel terminates after sending the response. Check the final
        // status again in case another listener handled this request.
        app()->terminating(function () use ($response, $path, $siteId, $referrer, $agent) {
            if ($response->getStatusCode() === 404) {
                FailSafe::run(fn () => $this->record($path, $siteId, $referrer, $agent));
            }
        });
    }

    private static function upsert(array $values, array $update): void
    {
        $now = now()->utc();
        DB::table(self::LOG)->upsert($values + ['uid' => (string)Str::uuid(), 'dateCreated' => $now, 'dateUpdated' => $now],
            ['siteId', 'uriHash'], $update + ['dateUpdated' => $now]);
    }

    public static function fromControlPanel(string $referrer): bool
    {
        $cp = parse_url(Url::cpUrl());
        $ref = parse_url($referrer);
        if (!is_array($cp) || !is_array($ref) || !isset($cp['host'], $ref['host']) || strcasecmp($cp['host'], $ref['host']) !== 0) {
            return false;
        }
        $cpPath = rtrim($cp['path'] ?? '', '/') . '/';

        return str_starts_with(rtrim($ref['path'] ?? '', '/') . '/', $cpPath);
    }

    private static function fullKey(): string
    {
        return 'livehand-seo:404-full:'.max(100, Plugin::settings()->notFoundMaxRows);
    }

    /** Serialize new addresses across sites. Repeat hits bypass this lock. */
    private static function admit(array $values, array $update): bool
    {
        $key = self::fullKey();
        if (Cache::has($key)) {
            return false;
        }

        return DB::transaction(static function () use ($values, $update, $key) {
            $timeout = null;
            if (DB::connection()->isMysql()) {
                $timeout = (int)DB::scalar('select @@session.innodb_lock_wait_timeout');
                DB::statement('set session innodb_lock_wait_timeout = 1');
            } elseif (DB::connection()->isPgsql()) {
                DB::statement("set local lock_timeout = '1s'");
            }
            try {
                // The plugin row exists on every installation, including upgrades.
                DB::table('plugins')->where('handle', 'livehand-seo')->lockForUpdate()->firstOrFail();
                $limit = max(100, Plugin::settings()->notFoundMaxRows);
                $count = DB::table(self::LOG)->count();
                if ($count >= $limit) {
                    DB::afterCommit(static fn () => Cache::put($key, true, 15));
                    // Another writer may have added this address while we waited.
                    return DB::table(self::LOG)->where(['siteId'=>$values['siteId'], 'uriHash'=>$values['uriHash']])
                        ->update($update + ['dateUpdated' => now()->utc()]) > 0;
                }
                self::upsert($values, $update);
                if ($count + 1 === $limit) {
                    DB::afterCommit(static fn () => Cache::put($key, true, 15));
                }

                return true;
            } finally {
                if ($timeout !== null) {
                    DB::statement('set session innodb_lock_wait_timeout = '.$timeout);
                }
            }
        });
    }

    /** Logs one 404. Never throws: logging must not break the 404 page. */
    public function record(string $path, int $siteId, ?string $referrer = null, ?string $userAgent = null): bool
    {
        try {
            $source = RedirectPath::normalize($path);
            if ($source === '' || RedirectPath::sourceError($source) !== null) {
                return false;
            }
            if (Plugin::settings()->notFoundIgnoreProbes && ProbeFilter::isProbe($source)) {
                return false;
            }
            $bot = CrawlerDetector::detect($userAgent);
            $this->countDay($siteId, $bot !== null);
            $referrer = Referrer::clean($referrer);
            $now = now()->utc();

            $update = [
                'hitCount' => TrafficRows::add(self::LOG, 1, 'hitCount'),
                'lastSeenAt' => $now,
            ];
            if ($bot !== null) {
                $update['botHits'] = TrafficRows::add(self::LOG, 1, 'botHits');
                $update['lastBot'] = $bot;
            }
            if ($referrer !== null) {
                $update['lastReferrer'] = $referrer;
            }
            // Full (notFoundMaxRows): only addresses already logged are
            // counted, so a burst of made-up addresses can't grow the table
            // between garbage collections.
            $uriHash = RedirectPath::hash($source);
            if (DB::table(self::LOG)->where(['siteId' => $siteId, 'uriHash' => $uriHash])->update($update + ['dateUpdated' => $now]) > 0) {
                return true;
            }
            return self::admit([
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
            // On a busy database, skipping one is better than making it wait longer. Laravel doesn't know PostgreSQL's code for that.
            if ($e->getCode() !== '55P03' && !$this->causedByConcurrencyError($e)) {
                FailSafe::report($e);
            }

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
            $removed += DB::table(self::LOG)->whereIn('uriHash', $chunk)
                ->when($siteId !== null, fn ($q) => $q->where('siteId', $siteId))->delete();
        }
        return $removed;
    }

    public function forgetAnsweredBy(PatternMatcher $patterns, ?int $siteId): int
    {
        if ($patterns->isEmpty()) {
            return 0;
        }
        $query = DB::table(self::LOG)->select(['id', 'uri', 'siteId'])
            ->when($siteId !== null, fn ($q) => $q->where('siteId', $siteId));
        $removed = 0;
        foreach ($query->lazyById(500)->chunk(500) as $rows) {
            $ids = $rows->filter(fn ($row) => $patterns->find($row->uri, (string)$row->siteId) !== null)->pluck('id')->all();
            $removed += $this->delete($ids);
        }
        return $removed;
    }

    public function deleted(int $id, string $title, array $uris): void
    {
        $redirects = app(Redirects::class);
        $now = now()->utc();
        foreach ($uris as $siteId => $uri) {
            $source = RedirectPath::normalize($uri);
            if ($source === '' || ($redirects->isServing() && $redirects->match($source, $siteId))) {
                continue;
            }
            $deleted = ['lastSeenAt' => $now, 'ignored' => false, 'deletedElementId' => $id,
                'deletedTitle' => mb_substr($title, 0, 255)];
            self::admit($deleted + [
                'siteId' => $siteId, 'uriHash' => RedirectPath::hash($source), 'uri' => $source,
                'hitCount' => 0, 'botHits' => 0, 'firstSeenAt' => $now,
            ], $deleted);
        }
    }

    public function restored(int $id): void
    {
        DB::table(self::LOG)->where('deletedElementId', $id)->delete();
    }

    public function prune(): int
    {
        $settings = Plugin::settings();
        $removed = DB::table(self::LOG)->where('lastSeenAt', '<', now()->utc()->subDays(max(1, $settings->notFoundRetentionDays)))->delete();
        DB::table(self::DAILY)->where('day', '<', now(Cms::timezone())->subDays(self::DAILY_DAYS - 1)->toDateString())->delete();
        $over = DB::table(self::LOG)->count() - max(100, $settings->notFoundMaxRows);
        if ($over > 0) {
            $oldest = DB::table(self::LOG)->orderBy('lastSeenAt')->orderBy('id')->limit($over)->pluck('id');
            foreach ($oldest->chunk(500) as $chunk) {
                $removed += $this->delete($chunk->all());
            }
        }
        return $removed;
    }

    public const DAILY_DAYS = 90;

    public const CHART_DAYS = 30;

    /**
     * Adds a 404 to its site's count for today (Craft's time zone): every
     * one, whether or not its address is kept in the log.
     */
    private function countDay(int $siteId, bool $bot): void
    {
        $day = (new DateTime('now', new \DateTimeZone(Cms::timezone())))->format('Y-m-d');
        TrafficRows::count(self::DAILY, ['siteId' => $siteId, 'day' => $day, 'hits' => 1, 'botHits' => (int)$bot], [
            'hits' => TrafficRows::add(self::DAILY, 1),
            'botHits' => TrafficRows::add(self::DAILY, (int)$bot, 'botHits'),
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
        $today = new DateTime('now', new \DateTimeZone(Cms::timezone()));
        $first = (clone $today)->modify('-' . max(0, $days - 1) . ' days')->format('Y-m-d');
        $counts = DB::table(self::DAILY)->select('day')->selectRaw('SUM(hits) as total, SUM('
            .DB::connection()->getQueryGrammar()->wrap('botHits').') as bots')
            ->where('day', '>=', $first)->when($siteId !== null, fn ($q) => $q->where('siteId', $siteId))
            ->groupBy('day')->get()->keyBy('day');
        $daily = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = (clone $today)->modify("-{$i} days")->format('Y-m-d');
            $daily[] = ['day' => $day, 'hits' => (int)($counts[$day]->total ?? 0), 'botHits' => (int)($counts[$day]->bots ?? 0)];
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
        $query = $this->filtered($ignored, $siteId)->orderByDesc('hitCount')->orderBy('id');
        $sites = app(Sites::class);
        foreach ($query->lazy(500) as $item) {
            $row = (array)$item;
            fputcsv($out, [
                '/' . ltrim((string)$row['uri'], '/'),
                (string)$sites->getSiteById((int)$row['siteId'], true)?->handle,
                (int)$row['hitCount'],
                (int)$row['botHits'],
                (string)$row['lastBot'],
                Carbon::parse($row['firstSeenAt'], 'UTC')->timezone(Cms::timezone())->format(\DateTimeInterface::ATOM),
                Carbon::parse($row['lastSeenAt'], 'UTC')->timezone(Cms::timezone())->format(\DateTimeInterface::ATOM),
                (string)$row['lastReferrer'],
                (bool)$row['ignored'] ? 'yes' : 'no',
            ], ',', '"', '');
        }
        rewind($out);
        $csv = (string)stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    // The CP screen ----------------------------------------------------------

    /**
     * @param array{siteId?: int|list<int>|null, ignored?: bool, sort?: string, page?: int} $filters
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function list(array $filters = []): array
    {
        $query = $this->filtered((bool)($filters['ignored'] ?? false), $filters['siteId'] ?? null);
        $total = $query->count();
        $sort = $filters['sort'] ?? 'hits';
        if (!in_array($sort, ['recent', 'new'], true)) {
            $query->orderByDesc('hitCount');
        }
        $rows = $query->orderByDesc($sort === 'new' ? 'firstSeenAt' : 'lastSeenAt')->orderByDesc('id')
            ->forPage(max(1, (int)($filters['page'] ?? 1)), self::PAGE_SIZE)->get()
            ->map(static fn ($row) => (array)$row)->all();

        return compact('rows', 'total');
    }

    private function filtered(bool $ignored, int|array|null $siteId): Builder
    {
        return DB::table(self::LOG)->where('ignored', $ignored)->when($siteId !== null, fn ($q) => $q->whereIn('siteId', (array)$siteId));
    }

    public function count(bool $ignored = false, ?int $siteId = null): int
    {
        return $this->filtered($ignored, $siteId)->count();
    }

    public function getRow(int $id): ?array
    {
        $row = DB::table(self::LOG)->find($id);
        return $row ? (array)$row : null;
    }

    public function setIgnored(array $ids, bool $ignored): int
    {
        return DB::table(self::LOG)->whereIn('id', $ids)->update(['ignored' => $ignored, 'dateUpdated' => now()->utc()]);
    }

    public function markGone(array $ids): int
    {
        $count = 0;
        foreach (DB::table(self::LOG)->whereIn('id', $ids)->get() as $row) {
            $errors = app(Redirects::class)->saveManual(['source' => $row->uri, 'siteId' => $row->siteId, 'statusCode' => 410]);
            if ($errors === []) {
                ++$count;
            }
        }
        return $count;
    }

    public function delete(array $ids): int
    {
        $count = DB::table(self::LOG)->whereIn('id', $ids)->delete();
        Cache::forget(self::fullKey());

        return $count;
    }

    public function clear(?int $siteId = null): int
    {
        $count = $this->filtered(false, $siteId)->delete();
        Cache::forget(self::fullKey());

        return $count;
    }

    public function suggestions(string $uri, int $siteId, int $limit = 3): array
    {
        $terms = SuggestionFinder::searchTerms($uri);
        if ($terms === null) {
            return [];
        }
        // First the slugs. An index has those of each site in order, so every part stops at its own limit. MySQL only
        // goes straight to a slug if the site's ID is part of the query. Without it, it reads from the site's first one.
        $slugs = static fn (string $operator, string $slug, int $count): Builder => DB::table(Pages::TABLE)->select('slug')->distinct()
            ->where('siteId', DB::raw($siteId))->where('slug', $operator, $slug)
            ->orderBy('slug', $operator === '<' ? 'desc' : 'asc')->limit($count);
        $near = $slugs('>=', $terms['slug'], self::NEIGHBORS)->unionAll($slugs('<', $terms['slug'], self::NEIGHBORS));
        foreach ($terms['words'] as $word) {
            $near->unionAll($slugs('>=', $word, self::PER_WORD));
        }
        $columns = ['s.elementId', 's.uri', 's.title'];
        $candidates = Pages::at([$terms['path'], ...$terms['parents']])->where('s.siteId', $siteId)->select($columns)
            ->unionAll(Pages::live($siteId)->whereIn('p.slug', $near->pluck('slug')->unique()->all())->select($columns)->limit(self::CANDIDATES))
            ->get()->map(static fn ($row) => new Candidate($row->uri, (string)$row->title, (string)$row->elementId));

        return SuggestionFinder::rank($uri, $candidates->all(), $limit);
    }
}
