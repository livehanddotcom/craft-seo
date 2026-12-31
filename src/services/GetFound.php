<?php

namespace livehand\seo\services;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\models\Site;
use livehand\seo\db\Table;
use livehand\seo\engine\Schema\IdentityType;
use livehand\seo\engine\Schema\PageType;
use livehand\seo\engine\Setup\GetFound as Steps;
use livehand\seo\Feature;
use livehand\seo\helpers\SiteContexts;
use livehand\seo\Plugin;
use livehand\seo\sources\PageSources;
use yii\base\Component;

/**
 * "Get found" on the overview: what the owner of a site does elsewhere, such
 * as in Google Search Console, and which of it they marked as done. There's
 * a list for each host, since those places know a site by its domain.
 *
 * What's done is kept in the database: it's marked on the live site, where
 * the settings can be read-only. People don't find a copy of the site, so
 * there the list isn't shown.
 */
class GetFound extends Component
{
    /** What a host's list is called in Table::STATE, before a hash of the host. */
    private const STATE = 'get-found:';

    public function isAvailable(): bool
    {
        return Plugin::getInstance()->hasFeature(Feature::GetFound) && SiteContexts::isProduction();
    }

    /**
     * The hosts of the sites this person may edit, each with its steps and
     * the sitemaps to submit.
     *
     * @return array<string, array{host: string, sitemaps: list<string>, steps: array<string, array{name: string, text: string, link: string, url: string, help: string, isDone: bool}>}> by host
     */
    public function lists(): array
    {
        if (!$this->isAvailable()) {
            return [];
        }
        $byHost = [];
        foreach (Craft::$app->getSites()->getEditableSites() as $site) {
            $host = self::host($site);
            if ($host !== null) {
                $byHost[$host][] = $site;
            }
        }
        $done = $this->done(array_map('strval', array_keys($byHost)));
        $lists = [];
        foreach ($byHost as $host => $sites) {
            $host = (string)$host;
            $steps = [];
            foreach (self::stepsFor($sites) as $key => $step) {
                $steps[$key] = [
                    'name' => Craft::t('livehand-seo', $step['name']),
                    'text' => Craft::t('livehand-seo', $step['text']),
                    'link' => Craft::t('livehand-seo', $step['link']),
                    'isDone' => in_array($key, $done[$host] ?? [], true),
                ] + $step;
            }
            $sitemaps = array_merge(...array_map(Plugin::getInstance()->getCrawl()->sitemapUrls(...), $sites));
            $lists[$host] = ['host' => $host, 'sitemaps' => array_values(array_unique($sitemaps)), 'steps' => $steps];
        }

        return $lists;
    }

    /** Marks a step as done, or as not done yet. */
    public function mark(string $host, string $step, bool $isDone): void
    {
        // One at a time: two people marking at once would lose one of the marks.
        $mutex = Craft::$app->getMutex();
        $lock = 'livehand-seo:' . self::name($host);
        $hasLock = $mutex->acquire($lock, 5);
        try {
            $this->markNow($host, $step, $isDone);
        } finally {
            if ($hasLock) {
                $mutex->release($lock);
            }
        }
    }

    private function markNow(string $host, string $step, bool $isDone): void
    {
        $done = array_values(array_diff($this->done([$host])[$host] ?? [], [$step]));
        if ($isDone) {
            $done[] = $step;
        }
        $name = self::name($host);
        if ($done === []) {
            Db::delete(Table::STATE, ['name' => $name]);

            return;
        }
        $value = Json::encode(['host' => $host, 'done' => $done]);
        Db::upsert(Table::STATE, ['name' => $name, 'value' => $value], ['value' => $value]);
    }

    /**
     * The steps marked as done.
     *
     * @param list<string> $hosts
     * @return array<string, list<string>> by host
     */
    private function done(array $hosts): array
    {
        $done = [];
        foreach ((new Query())->select(['value'])->from(Table::STATE)->where(['name' => array_map(self::name(...), $hosts)])->column() as $value) {
            $stored = Json::decodeIfJson((string)$value);
            if (is_array($stored) && is_string($stored['host'] ?? null) && is_array($stored['done'] ?? null)) {
                $done[$stored['host']] = array_values(array_filter($stored['done'], 'is_string'));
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
        $plugin = Plugin::getInstance();
        $types = array_unique(array_merge(...array_map(self::contentTypes(...), $sites)));
        $is = static fn(callable $test): bool => array_filter($sites, $test) !== [];

        return Steps::steps(
            areAiCrawlersMissing: $plugin->getAiTraffic()->silence(array_map(static fn(Site $site): int => (int)$site->id, $sites)) !== null,
            isLocalBusiness: $is(static fn(Site $site): bool => ($plugin->getIdentity()->getConfig($site->getGroup())['type'] ?? null) === IdentityType::LocalBusiness->value),
            isShop: in_array(PageType::Product->value, $types, true),
            isPublisher: in_array(PageType::NewsArticle->value, $types, true) || $is($plugin->getNewsSitemap()->isActive(...)),
        );
    }

    /**
     * What a site's pages are, by its SEO defaults: articles, products, …
     *
     * @return list<string>
     */
    private static function contentTypes(Site $site): array
    {
        $defaults = Plugin::getInstance()->getDefaults();
        $types = [];
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            if (($section->getSiteSettings()[$site->id] ?? null)?->hasUrls) {
                foreach ($section->getEntryTypes() as $entryType) {
                    $types[] = $defaults->getEntryTypeDefaults((string)$entryType->uid)['schemaType'] ?? null;
                }
            }
        }
        foreach (PageSources::active() as $source) {
            foreach ($source->groups() as $group) {
                if ($source->hasUrls($group, (int)$site->id)) {
                    $types[] = $source->defaultPageType()?->value;
                }
            }
        }

        return array_values(array_filter($types, 'is_string'));
    }

    /** With or without "www." it's the same site to those places. */
    private static function host(Site $site): ?string
    {
        $host = $site->hasUrls && $site->enabled ? parse_url((string)$site->getBaseUrl(), PHP_URL_HOST) : null;

        return is_string($host) && $host !== '' ? (string)preg_replace('/^www\./', '', strtolower($host)) : null;
    }

    private static function name(string $host): string
    {
        return self::STATE . sha1($host);
    }
}
