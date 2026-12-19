<?php

namespace livehand\seo\helpers;

use craft\elements\Asset;
use craft\models\Site;

/**
 * Asset lookups and URLs that hold up across sites and in queue jobs.
 */
final class Assets
{
    /**
     * Finds an asset by ID or UID, preferring its version in $siteId.
     *
     * Not limited to that site: volumes default to "custom" propagation
     * (Craft 5.12+), where an asset only exists in the site it was
     * uploaded in. A logo or social image chosen in English must still
     * work on the German version of the page.
     */
    public static function find(int|string $ref, ?int $siteId = null): ?Asset
    {
        $query = Asset::find()->site('*')->unique();
        if ($siteId !== null) {
            $query->preferSites([$siteId]);
        }
        is_int($ref) ? $query->id($ref) : $query->uid($ref);
        $asset = $query->one();

        return $asset instanceof Asset ? $asset : null;
    }

    /**
     * Makes a filesystem URL absolute, using the site's scheme and host.
     *
     * Documents are resolved in queue jobs, which run from the console.
     * There, a filesystem URL based on `@web` comes out root-relative
     * ("/uploads/logo.png"), and og:image and JSON-LD need full URLs.
     */
    public static function absoluteUrl(string $url, Site $site): ?string
    {
        if (preg_match('~^https?://~i', $url)) {
            return $url;
        }

        $parts = parse_url((string)$site->getBaseUrl());
        if (!is_array($parts) || !isset($parts['host'])) {
            return null;
        }
        $scheme = $parts['scheme'] ?? 'https';
        if (str_starts_with($url, '//')) {
            return "{$scheme}:{$url}";
        }
        if (!str_starts_with($url, '/')) {
            return null;
        }

        return "{$scheme}://{$parts['host']}" . (isset($parts['port']) ? ':' . $parts['port'] : '') . $url;
    }
}
