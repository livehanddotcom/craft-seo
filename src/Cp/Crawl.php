<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Engine\Crawl\CrawlPolicy;
use LiveHand\Seo\Engine\Crawl\RobotsHeaderRules;
use LiveHand\Seo\Engine\Crawl\RobotsTxtBuilder;
use LiveHand\Seo\Plugin;
use CraftCms\Cms\Site\Data\Site;
use Illuminate\Http\Request;

final class Crawl
{
    public const EXTRA_RULES_MAX = 20000;
    public const HEADERS_KEY = 'livehandSeo.robotsHeaders';
    public const CONFIG_KEY = 'livehandSeo.crawl';

    public function policy(): CrawlPolicy
    {
        return CrawlPolicy::fromArray($this->config());
    }

    public function extraRules(): string
    {
        $value = $this->config()['extraRules'] ?? '';

        return is_string($value) ? $value : '';
    }

    public function save(CrawlPolicy $policy, string $extraRules): void
    {
        $config = $policy->toArray();
        $extraRules = trim(str_replace(["\r\n", "\r"], "\n", $extraRules));
        if ($extraRules !== '') {
            $config['extraRules'] = $extraRules;
        }

        app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class)->set(self::CONFIG_KEY, $config, 'Update crawler and AI policy');
    }

    private function config(): array
    {
        $value = app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class)->get(self::CONFIG_KEY);

        return is_array($value) ? $value : [];
    }

    public function physicalFile(): ?string
    {
        $path = public_path('robots.txt');
        if (!is_file($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        return $contents === false ? '' : $contents;
    }

    public function robotsTxt(Site $site, ?bool $production = null): string
    {
        $blockAll = $production === null ? $this->blocksEverything() : !$production;

        return RobotsTxtBuilder::build($this->policy(), $this->sitemapUrls($site), $this->extraRules(), $blockAll);
    }

    public function blocksEverything(): bool
    {
        return Plugin::settings()->noindexNonProduction && !app()->environment(Plugin::settings()->productionEnvironments);
    }

    public function sitemapUrls(Site $site): array
    {
        if (!Plugin::settings()->sitemapsEnabled) {
            return [];
        }

        $origin = self::origin($site);
        $urls = [];
        foreach ($this->sitesOnHost($origin) as $candidate) {
            $urls[] = rtrim((string)$candidate->getBaseUrl(), '/').'/sitemap.xml';
        }

        return $urls;
    }

    public function hostSites(): array
    {
        $hosts = [];
        foreach (app(\CraftCms\Cms\Site\Sites::class)->getAllSites(false) as $site) {
            $origin = self::origin($site);
            if ($origin === null) {
                continue;
            }
            $current = $hosts[$origin] ?? null;
            if ($current === null || strlen((string)$site->getBaseUrl()) < strlen((string)$current->getBaseUrl())) {
                $hosts[$origin] = $site;
            }
        }

        return $hosts;
    }

    /** The main site of the host which was asked. Behind a proxy, the request may not know that it's https. */
    public function siteAt(Request $request): ?Site
    {
        $sites = $this->hostSites();

        return $sites[$request->getSchemeAndHttpHost()] ?? array_find($sites, static fn (Site $site) =>
            strcasecmp((string)parse_url((string)$site->getBaseUrl(), PHP_URL_HOST), $request->getHost()) === 0);
    }

    public function servedRobotsTxt(?Site $site = null): string
    {
        $physical = $this->physicalFile();
        if ($physical !== null) {
            return $physical;
        }
        $hosts = $this->hostSites();
        $host = $site !== null ? ($hosts[self::origin($site) ?? ''] ?? null) : null;
        $host ??= reset($hosts) ?: null;

        return $host !== null ? $this->robotsTxt($host, production: true) : '';
    }

    private function sitesOnHost(?string $origin): array
    {
        if ($origin === null) {
            return [];
        }

        return array_values(array_filter(
            app(\CraftCms\Cms\Site\Sites::class)->getAllSites(false)->all(),
            static fn(Site $site): bool => $site->hasUrls && self::origin($site) === $origin,
        ));
    }

    private static function origin(Site $site): ?string
    {
        $url = $site->hasUrls ? $site->getBaseUrl() : null;
        $parts = $url !== null ? parse_url($url) : false;
        if ($parts === false || !isset($parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme'] ?? 'https');

        return $scheme . '://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    public function saveRobotsHeaders(array $rows): void
    {
        $clean = RobotsHeaderRules::rows($rows);
        $config = app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class);
        if ($clean === []) {
            $config->remove(self::HEADERS_KEY, 'Remove robots header rules');
        } else {
            // Keyed by position: Project Config keeps keys, and lists would be re-indexed out of order.
            $keyed = [];
            foreach ($clean as $i => $row) {
                $keyed['rule' . str_pad((string)$i, 3, '0', STR_PAD_LEFT)] = $row;
            }
            $config->set(self::HEADERS_KEY, $keyed, 'Update robots header rules');
        }
    }
}
