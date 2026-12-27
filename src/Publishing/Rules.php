<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Cms;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Support\Arr;
use LiveHand\Seo\Engine\Crawl\RobotsHeaderRules;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Plugin;

/** Fingerprints of the rules pages are made with. A different one means the pages need checking. */
final class Rules
{
    /** Another version can make other pages. */
    public static function plugin(): string
    {
        $plugin = Plugin::getInstance();
        return "$plugin->version|$plugin->edition";
    }

    /** What the output depends on besides Craft's pages, sites and project config: files and the environment. */
    public static function setup(): string
    {
        $routing = Cms::config()->routing;
        return substr(hash('sha256', json_encode([
            $routing->addTrailingSlashesToUrls,
            $routing->pageTrigger,
            // SiteState compares sites, including which one is x-default.
            Arr::except(config('craft.livehand-seo', []), 'xDefaultSites'),
            app()->environment(),
        ], JSON_THROW_ON_ERROR)), 0, 16);
    }

    /** Which content may be published as text. Text made under other rules is never served. */
    public static function text(): string
    {
        $config = app(ProjectConfig::class);
        // Craft can reload associative keys in a different order from YAML.
        $rules = [(array)$config->get('livehandSeo.fullText'), (new Defaults())->fullTextRules(),
            self::robots()->toArray()];

        return hash('sha256', serialize(Arr::sortRecursive($rules)));
    }

    /** The X-Robots-Tag headers, by path. */
    public static function robots(): RobotsHeaderRules
    {
        $rows = self::robotsRows();
        ksort($rows, SORT_STRING);

        return RobotsHeaderRules::fromArray(array_values($rows));
    }

    /** Most sites have none, and every request asks. */
    public static function hasRobots(): bool
    {
        return self::robotsRows() !== [];
    }

    private static function robotsRows(): array
    {
        return Feature::XRobotsTagRules->enabled() ? (array)app(ProjectConfig::class)->get('livehandSeo.robotsHeaders') : [];
    }

    /** Whether pages have a Markdown version. */
    public static function hasMarkdown(): bool
    {
        return Plugin::settings()->markdownPages && Feature::MarkdownEndpoints->enabled();
    }

    public static function storesText(): bool
    {
        $settings = Plugin::settings();
        return $settings->markdownPages || $settings->llmsFullTxt;
    }
}
