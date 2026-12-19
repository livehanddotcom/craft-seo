<?php

namespace livehand\seo\helpers;

use Craft;
use craft\helpers\App;
use craft\models\Site;
use livehand\seo\Plugin;
use livehand\seo\engine\Site\SiteContext;

/**
 * Maps Craft sites onto the core's SiteContext.
 */
final class SiteContexts
{
    public static function fromSite(Site $site): SiteContext
    {
        return new SiteContext(
            id: (string)$site->id,
            handle: $site->handle,
            // The name set for titles in the site's SEO defaults, else the site's own.
            name: Plugin::getInstance()->getDefaults()->siteName($site),
            baseUrl: $site->getBaseUrl() ?? '',
            language: $site->language,
            isPrimary: (bool)$site->primary,
            environment: self::environment(),
            isXDefault: XDefault::isXDefault($site),
        );
    }

    /**
     * The current environment, normalized: SiteContext::ENV_PRODUCTION when
     * CRAFT_ENVIRONMENT is one of the configured production names, or isn't
     * set at all (see Settings::$productionEnvironments for why).
     */
    public static function environment(): string
    {
        $env = Craft::$app->env;
        if ($env === null || $env === '' || !self::isEnvironmentSet($env)) {
            return SiteContext::ENV_PRODUCTION;
        }

        $production = array_map('strtolower', Plugin::getInstance()->getSettings()->productionEnvironments);

        return in_array(strtolower($env), $production, true) ? SiteContext::ENV_PRODUCTION : $env;
    }

    /**
     * Whether someone named the environment. With no name, Craft uses the
     * web server's host name on web requests (and nothing on the command
     * line): a live site would pass for an environment called
     * "www.example.com", and be hidden from search engines.
     */
    private static function isEnvironmentSet(string $env): bool
    {
        return $env !== ($_SERVER['SERVER_NAME'] ?? null)
            || defined('CRAFT_ENVIRONMENT')
            || App::env('CRAFT_ENVIRONMENT') !== null
            || App::env('ENVIRONMENT') !== null;
    }

    public static function isProduction(): bool
    {
        return self::environment() === SiteContext::ENV_PRODUCTION;
    }
}
