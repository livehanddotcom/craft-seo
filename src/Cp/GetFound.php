<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Sections;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LiveHand\Seo\Engine\Schema\IdentityType;
use LiveHand\Seo\Engine\Schema\PageType;
use LiveHand\Seo\Engine\Setup\GetFound as Steps;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Publishing\Defaults;

/**
 * "Get found" on the overview: what the owner of a site does elsewhere, such as in Google
 * Search Console, and which of it they marked as done. There's a list for each host, since
 * those places know a site by its domain.
 *
 * What's done is kept in the database: it's marked on the live site, where the settings
 * can be read-only. People don't find a copy of the site, so there the list isn't shown.
 */
final class GetFound
{
    private const TABLE = 'livehandseo_state';
    /** What a host's list is called there, before a hash of the host: the name can't be longer than that. */
    private const NAME = 'get-found:';

    /**
     * The hosts of the sites this person may edit, each with its steps and the sitemaps to submit.
     *
     * @return array<string, array{host: string, sitemaps: list<string>, steps: array<string, array{name: string, text: string, link: string, url: string, help: string, isDone: bool}>}> By host
     */
    public function lists(): array
    {
        if (!Feature::GetFound->enabled() || !SearchAccess::isProduction()) {
            return [];
        }
        $byHost = [];
        foreach (app(Sites::class)->getEditableSites() as $site) {
            $host = self::host($site);
            if ($host !== null) {
                $byHost[$host][] = $site;
            }
        }
        $done = $this->done(array_map(strval(...), array_keys($byHost)));
        $lists = [];
        foreach ($byHost as $host => $sites) {
            $host = (string)$host;
            $steps = [];
            foreach (self::stepsFor($sites) as $key => $step) {
                $steps[$key] = [
                    'name' => Text::t($step['name']),
                    'text' => Text::t($step['text']),
                    'link' => Text::t($step['link']),
                    'isDone' => in_array($key, $done[$host] ?? [], true),
                ] + $step;
            }
            $sitemaps = array_merge(...array_map(app(Crawl::class)->sitemapUrls(...), $sites));
            $lists[$host] = ['host' => $host, 'sitemaps' => array_values(array_unique($sitemaps)), 'steps' => $steps];
        }

        return $lists;
    }

    /** Marks a step as done, or as not done yet. */
    public function mark(string $host, string $step, bool $isDone): void
    {
        // One at a time: two people marking at once would lose one of the marks.
        Cache::lock('livehand-seo:'.self::name($host), 10)->block(5, fn () => $this->markNow($host, $step, $isDone));
    }

    private function markNow(string $host, string $step, bool $isDone): void
    {
        $done = array_values(array_diff($this->done([$host])[$host] ?? [], [$step]));
        if ($isDone) {
            $done[] = $step;
        }
        if ($done === []) {
            DB::table(self::TABLE)->where('name', self::name($host))->delete();

            return;
        }
        DB::table(self::TABLE)->upsert([[
            'name' => self::name($host), 'value' => json_encode(['host' => $host, 'done' => $done], JSON_THROW_ON_ERROR),
            'uid' => (string)Str::uuid(), 'dateCreated' => now()->utc(), 'dateUpdated' => now()->utc(),
        ]], ['name'], ['value', 'dateUpdated']);
    }

    /**
     * The steps marked as done.
     *
     * @param list<string> $hosts
     * @return array<string, list<string>> By host
     */
    private function done(array $hosts): array
    {
        $done = [];
        foreach (DB::table(self::TABLE)->whereIn('name', array_map(self::name(...), $hosts))->pluck('value') as $value) {
            $stored = json_decode((string)$value, true);
            if (is_array($stored) && is_string($stored['host'] ?? null) && is_array($stored['done'] ?? null)) {
                $done[$stored['host']] = array_values(array_filter($stored['done'], is_string(...)));
            }
        }

        return $done;
    }

    /**
     * What there is to do for the sites of one host.
     *
     * @param non-empty-list<Site> $sites
     * @return array<string, array{name: string, text: string, link: string, url: string, help: string}>
     */
    private static function stepsFor(array $sites): array
    {
        // Where they have pages, and what these are by the SEO defaults: articles, products, …
        $sections = array_filter(app(Sections::class)->getAllSections()->all(), static fn (Section $section): bool =>
            array_any($sites, static fn (Site $site): bool => (bool)($section->getSiteSettings()[$site->id]->hasUrls ?? false)));
        $news = Feature::NewsSitemap->enabled() ? app(NewsSitemap::class)->settings()['sections'] : [];
        $defaults = new Defaults();
        $types = [];
        foreach ($sections as $section) {
            foreach ($section->getEntryTypes() as $entryType) {
                $types[] = $defaults->getEntryTypeDefaults((string)$entryType->uid)['schemaType'] ?? null;
            }
        }

        return Steps::steps(
            areAiCrawlersMissing: app(AiTraffic::class)->silence(array_map(static fn (Site $site): int => (int)$site->id, $sites)) !== null,
            isLocalBusiness: array_any($sites, static fn (Site $site): bool => (app(Identity::class)->getConfig($site->getGroup())['type'] ?? null) === IdentityType::LocalBusiness->value),
            isShop: in_array(PageType::Product->value, $types, true),
            isPublisher: in_array(PageType::NewsArticle->value, $types, true) || array_any($sections, static fn (Section $section): bool => in_array($section->uid, $news, true)),
        );
    }

    /** With or without "www." it's the same site to those places. */
    private static function host(Site $site): ?string
    {
        $host = $site->hasUrls && $site->enabled ? parse_url((string)$site->getBaseUrl(), PHP_URL_HOST) : null;

        return is_string($host) && $host !== '' ? (string)preg_replace('/^www\./', '', strtolower($host)) : null;
    }

    private static function name(string $host): string
    {
        return self::NAME.sha1($host);
    }
}
