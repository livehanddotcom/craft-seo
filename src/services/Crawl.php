<?php

namespace livehand\seo\services;

use Craft;
use craft\events\ConfigEvent;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\web\Request;
use craft\web\View;
use livehand\seo\engine\Crawl\CrawlPolicy;
use livehand\seo\engine\Crawl\RobotsHeaderRules;
use livehand\seo\engine\Crawl\RobotsTxtBuilder;
use livehand\seo\helpers\SiteContexts;
use livehand\seo\Feature;
use livehand\seo\jobs\RefreshRobotsRulePages;
use livehand\seo\Plugin;
use yii\base\Component;
use yii\web\Response;

/**
 * Crawler and AI policy, and the robots.txt built from it.
 *
 * The policy lives in Project Config, so it deploys with code:
 *
 *   livehandSeo.crawl: { aiSearch, aiUserFetch, aiTraining, contentSignal, extraRules }
 *
 * robots.txt is built on each request; it only reads config and the site
 * list, so there's nothing to cache or refresh when the policy changes.
 */
class Crawl extends Component
{
    public const CONFIG_KEY = 'livehandSeo.crawl';

    /** Longest accepted hand-written rules, in characters. */
    public const EXTRA_RULES_MAX = 20000;

    /** Per-path X-Robots-Tag rules, keyed by position. */
    public const HEADERS_KEY = 'livehandSeo.robotsHeaders';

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

        Craft::$app->getProjectConfig()->set(self::CONFIG_KEY, $config, 'Update crawler and AI policy');
    }

    /**
     * The robots.txt served for the site's host.
     *
     * @param bool|null $production null for the current environment; true
     *     to preview what production serves
     */
    public function robotsTxt(Site $site, ?bool $production = null): string
    {
        $blockAll = $production === null ? $this->blocksEverything() : !$production;

        return RobotsTxtBuilder::build($this->policy(), $this->sitemapUrls($site), $this->extraRules(), $blockAll);
    }

    /** Whether this environment serves a robots.txt that blocks every crawler. */
    public function blocksEverything(): bool
    {
        return Plugin::getInstance()->getSettings()->noindexNonProduction && !SiteContexts::isProduction();
    }

    /**
     * robots.txt applies to a whole host, so it lists the sitemap of every
     * site on the same scheme, host and port: /de/ and /brand/ sites
     * included.
     *
     * @return list<string>
     */
    public function sitemapUrls(Site $site): array
    {
        if (!Plugin::getInstance()->getSettings()->sitemapsEnabled) {
            return [];
        }

        $origin = self::origin($site);
        $urls = [];
        foreach ($this->sitesOnHost($origin) as $candidate) {
            $urls[] = UrlHelper::siteUrl('sitemap.xml', null, null, $candidate->id);
        }

        return $urls;
    }

    /**
     * One site per host, for previews: the site at the shortest base URL
     * (normally the one at "/").
     *
     * @return array<string, Site> keyed by origin
     */
    public function hostSites(): array
    {
        $hosts = [];
        foreach (Craft::$app->getSites()->getAllSites(false) as $site) {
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
        $exact = $sites[strtolower((string)$request->getHostInfo())] ?? null;
        if ($exact !== null) {
            return $exact;
        }
        foreach ($sites as $origin => $site) {
            if (strcasecmp((string)parse_url($origin, PHP_URL_HOST), (string)$request->getHostName()) === 0) {
                return $site;
            }
        }

        return null;
    }

    /** A robots.txt in the web root, which the web server serves instead of ours. */
    public function physicalFile(): ?string
    {
        $path = Craft::getAlias('@webroot/robots.txt', false);
        if (!is_string($path) || !is_file($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        return $contents === false ? '' : $contents;
    }

    /**
     * The robots.txt crawlers get in production at a site's host (or the
     * first host): the web root file if there is one, else ours.
     */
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

    /** Whether the site's templates have a robots.txt, which ours replaces while it's on. */
    public function hasRobotsTemplate(): bool
    {
        return Craft::$app->getView()->doesTemplateExist('robots.txt', View::TEMPLATE_MODE_SITE);
    }

    /** @return list<Site> */
    private function sitesOnHost(?string $origin): array
    {
        if ($origin === null) {
            return [];
        }

        return array_values(array_filter(
            Craft::$app->getSites()->getAllSites(false),
            static fn(Site $site): bool => $site->hasUrls && self::origin($site) === $origin,
        ));
    }

    /** scheme://host[:port], lowercased, or null when the site has no URL. */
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

    /** @return array<string, mixed> */
    /**
     * The per-path X-Robots-Tag rules, when the edition has them. Rows live
     * in Project Config under HEADERS_KEY, in order.
     */
    public function robotsHeaderRules(): RobotsHeaderRules
    {
        if (!Plugin::getInstance()->hasFeature(Feature::XRobotsTagRules)) {
            return new RobotsHeaderRules();
        }
        $rows = Craft::$app->getProjectConfig()->get(self::HEADERS_KEY);
        $rows = is_array($rows) ? self::ordered($rows) : [];
        // Checked once per request (and per job), not on every response or page.
        $key = serialize($rows);
        if ($this->headerRules === null || $this->headerRules[0] !== $key) {
            $this->headerRules = [$key, RobotsHeaderRules::fromArray($rows)];
        }

        return $this->headerRules[1];
    }

    /** @var array{0: string, 1: RobotsHeaderRules}|null the rules, with the rows they came from */
    private ?array $headerRules = null;

    /** @param array<array-key, mixed> $rows as posted; cleaned rows are stored, none removes the setting */
    public function saveRobotsHeaders(array $rows): void
    {
        $clean = RobotsHeaderRules::rows($rows);
        $config = Craft::$app->getProjectConfig();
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

    /**
     * Rows stored keyed by position, in order.
     *
     * @param array<array-key, mixed> $rows
     * @return list<mixed>
     */
    public function registerProjectConfigHandlers(): void
    {
        $handler = [$this, 'handleChangedRobotsHeaders'];
        Craft::$app->getProjectConfig()
            ->onAdd(self::HEADERS_KEY, $handler)
            ->onUpdate(self::HEADERS_KEY, $handler)
            ->onRemove(self::HEADERS_KEY, $handler);
    }

    /**
     * The rules changed (saved here, or applied from project config): the
     * pages a changed rule for every crawler matches are refreshed, in the
     * background. Their header is sent from the new rules right away.
     */
    public function handleChangedRobotsHeaders(ConfigEvent $event): void
    {
        if (!Plugin::getInstance()->hasFeature(Feature::XRobotsTagRules)) {
            return;
        }
        $rows = static fn(mixed $value): array => RobotsHeaderRules::fromArray(is_array($value) ? self::ordered($value) : [])->toArray();
        $before = $rows($event->oldValue);
        $after = $rows($event->newValue);
        if ($before !== $after) {
            Craft::$app->getQueue()->push(new RefreshRobotsRulePages(['before' => $before, 'after' => $after]));
        }
    }

    private static function ordered(array $rows): array
    {
        ksort($rows, SORT_STRING);

        return array_values($rows);
    }

    /**
     * Adds the X-Robots-Tag headers of the rules matching the request's
     * path, to every response Craft sends for a site request.
     */
    public function addRobotsHeaders(Response $response): void
    {
        $rules = $this->robotsHeaderRules();
        $request = Craft::$app->getRequest();
        if ($rules->rules === [] || !$request instanceof Request || !$request->getIsSiteRequest()) {
            return;
        }
        $url = (string)$request->getUrl();
        $parts = parse_url($url);
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        foreach ($rules->headerValues($path) as $value) {
            $response->getHeaders()->add('X-Robots-Tag', $value);
        }
    }

    private function config(): array
    {
        $value = Craft::$app->getProjectConfig()->get(self::CONFIG_KEY);

        return is_array($value) ? $value : [];
    }
}
