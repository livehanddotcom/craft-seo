<?php

namespace livehand\seo\helpers;

use craft\base\Element;
use WeakMap;

/**
 * Element URLs, worked out once per element object. Resolving a page asks
 * for its URL and its other language versions' URLs several times (tags,
 * hreflang, breadcrumbs, sitemap row, checks), and Craft builds a URL from
 * the site's base URL each time: a quarter of a refresh's time, before.
 *
 * Kept only while the element's URI and site are what they were, and only
 * as long as the element object lives.
 */
final class ElementUrls
{
    /** @var WeakMap<Element, array{?string, ?int, ?string}>|null */
    private static ?WeakMap $urls = null;

    public static function of(Element $element): ?string
    {
        self::$urls ??= new WeakMap();
        $cached = self::$urls[$element] ?? null;
        if ($cached !== null && $cached[0] === $element->uri && $cached[1] === $element->siteId) {
            return $cached[2];
        }

        $url = $element->getUrl();
        self::$urls[$element] = [$element->uri, $element->siteId, $url];

        return $url;
    }
}
