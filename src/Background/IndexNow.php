<?php

declare(strict_types=1);

namespace LiveHand\Seo\Background;

use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use LiveHand\Seo\Cp\Text;
use LiveHand\Seo\Engine\Sitemap\IndexNow as Protocol;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\Later;
use LiveHand\Seo\Publishing\Pages;
use Throwable;

/**
 * Tells search engines about changed addresses.
 *
 * An address waits in the database, and is written in the transaction which stores
 * the page. So a notice can't be lost, and none is sent for a change which failed.
 * It's due at its `dateUpdated`, which is later if the service couldn't take it.
 */
final class IndexNow
{
    public const PING_WINDOW_SECONDS = 7 * 86400;
    public const RECENT_SECONDS = 86400;

    /** After a failure, wait as long as an address has waited already, within these limits. Give up after a day. */
    private const RETRY_SECONDS = [300, 3600];
    private const GIVE_UP_SECONDS = 86400;

    /** Submissions kept in the log. */
    private const LOG_KEEP = 50;

    /** The key, from the setting (a key or an environment variable), or null when none or not valid. */
    public function key(): ?string
    {
        $setting = trim(Plugin::settings()->indexNowKey);
        if ($setting === '' || !Plugin::getInstance()->hasFeature(Feature::IndexNow)) {
            return null;
        }
        $key = str_starts_with($setting, '$') ? env(substr($setting, 1)) : $setting;

        return is_string($key) && Protocol::isValidKey($key) ? $key : null;
    }

    public function isActive(): bool
    {
        return $this->key() !== null && app()->environment(Plugin::settings()->productionEnvironments);
    }

    /** Why nothing is sent, or null when submissions are on. */
    public function inactiveReason(): ?string
    {
        $setting = trim(Plugin::settings()->indexNowKey);
        if ($setting === '') {
            return Text::t('Off: no key is set in the plugin settings.');
        }
        if ($this->key() === null) {
            return str_starts_with($setting, '$')
                ? Text::t('Off: the environment variable {name} isn’t set, or isn’t a valid key.', ['name' => $setting])
                : Text::t('Off: the key isn’t valid.');
        }
        if (!app()->environment(Plugin::settings()->productionEnvironments)) {
            return Text::t('Off outside production. Submissions start when this environment is production.');
        }

        return null;
    }

    /** A page which is new, moved or has other content. */
    public function changed(int $siteId, int $id, string $url): void
    {
        $this->remember("$siteId:$id", $url);
    }

    /** Something about an address without an entry: a custom URL, a page of a template, or one which isn't in the sitemap any more. */
    public function urlChanged(int $siteId, string $url): void
    {
        $this->remember("$siteId:u".md5($url), $url);
    }

    public function customChanged(string $uid, mixed $before, mixed $after): void
    {
        if (!$this->isActive()) {
            return;
        }
        $site = app(Sites::class)->getAllSites()->firstWhere('uid', $uid);
        if (!$site || !($base = $site->getBaseUrl())) {
            return;
        }
        $rows = static function ($value) use ($base) {
            $urls = \LiveHand\Seo\Cp\Sitemaps::entries($value['urls'] ?? []);
            $dates = [];
            foreach (\LiveHand\Seo\Engine\Sitemap\CustomUrls::rows($urls, $base) as $row) {
                $dates[$row->loc] = $row->lastModified?->format('Y-m-d');
            }
            return $dates;
        };
        $old = $rows($before);
        $new = $rows($after);
        foreach ($new as $url => $date) {
            if (!array_key_exists($url, $old) || $old[$url] !== $date) {
                $this->urlChanged($site->id, $url);
            }
        }
        foreach (array_diff_key($old, $new) as $url => $_) {
            $this->urlChanged($site->id, $url);
        }
    }

    private function remember(string $key, string $url): void
    {
        if (!$this->isActive()) {
            return;
        }
        $stamp = now()->utc();
        // A newer change of the same page replaces this one, whichever finishes first.
        DB::table('livehandseo_state')->upsert([[
            'name' => "ping:$key", 'value' => $url, 'uid' => (string)Str::uuid(), 'dateCreated' => $stamp, 'dateUpdated' => $stamp,
        ]], ['name'], ['value', 'uid', 'dateCreated', 'dateUpdated']);
        DB::afterCommit(static fn () => Later::run('livehand-seo:indexnow', SubmitIndexNow::startIfDue(...)));
    }

    private static function due(): Builder
    {
        return DB::table('livehandseo_state')->useWritePdo()->where('name', 'like', 'ping:%')->where('dateUpdated', '<=', now()->utc());
    }

    public static function isWaiting(): bool
    {
        return self::due()->exists();
    }

    /** Sends the addresses which are due, one request for each site. The log says how it went. */
    public function submit(): void
    {
        $rows = self::due()->orderBy('id')->limit(Protocol::MAX_URLS)->get(['id', 'name', 'value', 'uid', 'dateCreated']);
        foreach ($rows->groupBy(static fn (object $row) => explode(':', $row->name)[1]) as $siteId => $waiting) {
            if ($this->send((int)$siteId, $waiting)) {
                self::each($waiting, static fn (Builder $query) => $query->delete());
                continue;
            }
            [$old, $rest] = $waiting->partition(static fn (object $row) => self::age($row) >= self::GIVE_UP_SECONDS);
            if ($old->isNotEmpty()) {
                self::each($old, static fn (Builder $query) => $query->delete());
                logger()->warning("IndexNow didn’t take {$old->count()} addresses for a day. They won’t be sent again.");
            }
            [$least, $most] = self::RETRY_SECONDS;
            $next = now()->utc()->addSeconds(max($least, min($most, (int)$rest->max(self::age(...)))));
            self::each($rest, static fn (Builder $query) => $query->update(['dateUpdated' => $next]));
        }
    }

    private static function age(object $row): int
    {
        return time() - (int)strtotime("$row->dateCreated UTC");
    }

    /** @param callable(Builder): mixed $change */
    private static function each(Collection $rows, callable $change): void
    {
        foreach ($rows->chunk(500) as $chunk) {
            // A page can have changed again while this was sent. That's another notice, with another ID.
            $change(DB::table('livehandseo_state')->whereIntegerInRaw('id', $chunk->pluck('id')->all())->whereIn('uid', $chunk->pluck('uid')->all()));
        }
    }

    /** @return bool Whether these are done: taken, refused for good, or not wanted any more. */
    private function send(int $siteId, Collection $rows): bool
    {
        $site = app(Sites::class)->getAllSites(true)->firstWhere('id', $siteId);
        $key = $this->key();
        $baseUrl = $site?->getBaseUrl();
        if (!$site?->enabled || !$site->hasUrls || $baseUrl === null || $key === null || !$this->isActive()) {
            return true;
        }
        $isDone = true;
        foreach (Protocol::requests($key, Protocol::keyLocation($baseUrl, $key), self::current($site, $rows)) as $request) {
            $status = null;
            try {
                $event = new SubmitIndexNowEvent($site, $request);
                event($event);
                $status = $event->statusCode ?? $this->client()
                    ->post(Protocol::ENDPOINT, $request)->status();
                ['ok' => $ok, 'message' => $message] = Protocol::outcome($status);
            } catch (Throwable $e) {
                $ok = false;
                $message = 'Couldn’t reach IndexNow: ' . $e->getMessage();
            }
            if (!$ok) {
                logger()->warning("IndexNow ({$site->handle}): {$message}");
            }
            $this->log($siteId, $request['urlList'], $status, $ok, $message);
            // No answer, too busy, or broken on their side.
            $isDone = $isDone && $status !== null && $status !== 429 && $status < 500;
        }

        return $isDone;
    }

    /**
     * Removed addresses, and changed pages which are still in the sitemap at that address.
     *
     * @return list<string>
     */
    private static function current(Site $site, Collection $rows): array
    {
        $urls = $pages = [];
        foreach ($rows as $row) {
            $id = explode(':', $row->name)[2];
            if (ctype_digit($id)) {
                $pages[(int)$id] = $row->value;
            } else {
                $urls[] = $row->value;
            }
        }
        foreach (array_chunk($pages, 500, true) as $chunk) {
            $listed = Pages::listed($site->id)->whereIntegerInRaw('p.elementId', array_keys($chunk))->pluck('p.url', 'p.elementId')->all();
            array_push($urls, ...array_values(array_intersect_assoc($chunk, $listed)));
        }

        return $urls;
    }

    /**
     * The latest submissions, newest first.
     *
     * @return list<array{siteId: int|null, urlCount: int, firstUrl: string|null, statusCode: int|null, ok: bool, message: string, dateCreated: string}>
     */
    public function recent(int $limit = 10): array
    {
        $rows = DB::table('livehandseo_indexnow')->orderByDesc('id')->limit($limit)
            ->get()->map(static fn ($row) => (array)$row)->all();

        return array_map(static fn (array $row): array => [
            'siteId' => $row['siteId'] !== null ? (int)$row['siteId'] : null,
            'urlCount' => (int)$row['urlCount'],
            'firstUrl' => $row['firstUrl'] !== null ? (string)$row['firstUrl'] : null,
            'statusCode' => $row['statusCode'] !== null ? (int)$row['statusCode'] : null,
            'ok' => (bool)$row['ok'],
            'message' => (string)$row['message'],
            'dateCreated' => (string)$row['dateCreated'],
        ], $rows);
    }

    private function client(): \Illuminate\Http\Client\PendingRequest
    {
        // Keep HTTP error responses for the protocol's status handling.
        return Http::withOptions(Http::create()->getOptions())->timeout(15)->connectTimeout(5)->withoutRedirecting();
    }

    /** @param list<string> $urls */
    private function log(int $siteId, array $urls, ?int $status, bool $ok, string $message): void
    {
        try {
            DB::table('livehandseo_indexnow')->insert([
                'uid' => (string)Str::uuid(), 'dateCreated' => now()->utc(), 'dateUpdated' => now()->utc(),
                'siteId' => $siteId,
                'urlCount' => count($urls),
                'firstUrl' => isset($urls[0]) ? mb_substr($urls[0], 0, 255) : null,
                'statusCode' => $status,
                'ok' => $ok,
                'message' => mb_substr($message, 0, 255),
            ]);
            $keepFrom = DB::table('livehandseo_indexnow')->orderByDesc('id')->offset(self::LOG_KEEP - 1)->value('id');
            if ($keepFrom !== null) {
                DB::table('livehandseo_indexnow')->where('id', '<', $keepFrom)->delete();
            }
        } catch (Throwable $e) {
            logger()->warning('Couldn’t log an IndexNow submission: ' . $e->getMessage());
        }
    }
}
