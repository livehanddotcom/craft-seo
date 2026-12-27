<?php

declare(strict_types=1);

namespace LiveHand\Seo\Background;

use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Url;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LiveHand\Seo\Publishing\Documents;
use LiveHand\Seo\Publishing\Pages;
use LiveHand\Seo\Publishing\Rules;

/**
 * Notices what Craft doesn't announce: another version of the plugin, and changes to
 * its config file, the environment or the sites' addresses, such as by a deploy.
 */
final class SiteState
{
    /** The web server and the command line can disagree about these. Don't go on checking pages for that. */
    private const MAX_CHANGES = 3;
    private const CHANGE_WINDOW = 86400;

    public function refreshIfChanged(): void
    {
        $current = self::current();
        if (!self::isSame(self::stored(), $current)) {
            Cache::lock('livehand-seo:site-state', 120)->get(fn () => $this->refresh($current));
        }
    }

    private function refresh(array $current): void
    {
        $stored = self::stored(); // again, under the lock
        if (self::isSame($stored, $current)) {
            return;
        }
        if ($stored === null) {
            // A first install can have Craft pages but no SEO documents yet.
            $isKnown = DB::table(Pages::TABLE)->exists();
            if ($isKnown || DB::table('elements_sites')->whereNotNull('uri')->exists()) {
                $this->recover();
            }
            self::store($current + ['changes' => $isKnown ? [time()] : []]);
            return;
        }
        $isSetup = ($stored['setup'] ?? null) !== $current['setup'];
        $isAll = $isSetup || ($stored['plugin'] ?? null) !== $current['plugin'];
        $sites = app(Sites::class)->getAllSites(true);
        $groups = $own = [];
        foreach ($sites as $site) {
            $now = $current['sites'][(string)$site->uid] ?? null;
            $then = $stored['sites'][(string)$site->uid] ?? null;
            // Without one of them, its address depends on the request, or the site is new:
            // its pages are saved as Craft adds them to it.
            if ($now && $then && $then['shared'] !== $now['shared']) {
                $groups[(int)$site->groupId] = true;
            } elseif ($now && $then && $then['own'] !== $now['own']) {
                $own[(int)$site->id] = true;
            }
        }
        $changes = array_values(array_filter($stored['changes'] ?? [], static fn (int $at): bool => $at > time() - self::CHANGE_WINDOW));
        if ($isAll || $groups || $own) {
            if (count($changes) >= self::MAX_CHANGES) {
                if (Cache::add('livehand-seo:site-state-held', 1, 3600)) {
                    logger()->warning('LiveHand SEO: the environment, the plugin’s config file or the sites’ addresses, names or languages keep changing between requests, so pages aren’t being refreshed for now. Check that they’re the same for the web server and the command line.');
                }
                return;
            }
            $changes[] = time();
            $shared = $sites->filter(static fn (Site $site) => isset($groups[$site->groupId]));
            CheckPages::start($isAll ? [] : $sites->filter(static fn (Site $site) => isset($groups[$site->groupId]) || isset($own[$site->id]))
                ->map(static fn (Site $site) => [$site->uid, null])->values()->all(),
                ($isSetup ? $sites : $shared)->pluck('id')->all());
        }
        // Sites whose address depends on the request keep what was recorded.
        $current['sites'] += array_intersect_key($stored['sites'], $sites->keyBy('uid')->all());
        self::store($current + ['changes' => $changes]);
    }

    /** Check every page of a site and its translations, or of all sites. */
    public function recover(?Site $site = null): void
    {
        $sites = $site ? app(Sites::class)->getSitesByGroupId((int)$site->groupId, true) : app(Sites::class)->getAllSites(true);
        CheckPages::start($site ? $sites->map(static fn (Site $site) => [$site->uid, null])->values()->all() : [],
            // Caches from before the plugin have no tags at all.
            DB::table(Pages::TABLE)->exists() ? [] : $sites->pluck('id')->all());
    }

    /** @return array{plugin: string, setup: string, sites: array<string,array{shared: string, own: string}>} */
    private static function current(): array
    {
        $documents = new Documents();
        $sites = [];
        foreach (app(Sites::class)->getAllSites(true) as $site) {
            if (!self::dependsOnRequest($site)) {
                $sites[(string)$site->uid] = [
                    'shared' => self::hash([(string)$site->getBaseUrl(), $site->language, (bool)$site->enabled, (bool)$site->primary, $documents->context($site)->isXDefault()]),
                    'own' => self::hash([$site->name]),
                ];
            }
        }
        return ['plugin' => Rules::plugin(), 'setup' => Rules::setup(), 'sites' => $sites];
    }

    /**
     * Whether the site's address depends on each request, so that it's different on the
     * command line: one without a host, or `@web` of Craft's package for older plugins.
     */
    public static function dependsOnRequest(Site $site): bool
    {
        $aliases = app(\CraftCms\Cms\Config\GeneralConfig::class)->aliases;
        $url = (string)$site->getBaseUrl(false);
        for ($i = 0; $i < 5; $i++) {
            if (preg_match('/^\$(\w+)(.*)$/s', $url, $match)) {
                $url = (string)env($match[1]) . $match[2];
            } elseif (preg_match('~^@web(?:/|$)~', $url) && !isset($aliases['@web'])) {
                return true;
            } elseif (preg_match('~^(@[^/]+)(.*)$~s', $url, $match) && is_string($aliases[$match[1]] ?? null)) {
                $url = $aliases[$match[1]] . $match[2];
            } else {
                break;
            }
        }
        $url = (string)$site->getBaseUrl();

        return $url !== '' && !Url::isAbsoluteUrl($url);
    }

    private static function isSame(?array $stored, array $current): bool
    {
        return $stored && ($stored['plugin'] ?? null) === $current['plugin'] && ($stored['setup'] ?? null) === $current['setup']
            && array_intersect_key($stored['sites'], $current['sites']) == $current['sites'];
    }

    /** @return ?array{sites: array<string,array{shared: string, own: string}>, plugin?: string, setup?: string, changes?: list<int>} */
    private static function stored(): ?array
    {
        $data = json_decode((string)DB::table('livehandseo_state')->where('name', 'sites')->value('value'), true);
        return is_array($data['sites'] ?? null) ? $data : null;
    }

    private static function store(array $data): void
    {
        DB::table('livehandseo_state')->upsert([[
            'name' => 'sites', 'value' => json_encode($data, JSON_THROW_ON_ERROR),
            'uid' => (string)Str::uuid(), 'dateCreated' => now()->utc(), 'dateUpdated' => now()->utc(),
        ]], ['name'], ['value', 'dateUpdated']);
    }

    private static function hash(array $values): string
    {
        return substr(hash('sha256', json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 16);
    }
}
