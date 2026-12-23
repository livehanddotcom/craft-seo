<?php

namespace livehand\seo\helpers;

use craft\base\Element;
use craft\base\ElementInterface;
use WeakMap;

/**
 * Element URLs, worked out once per element object. Resolving a page asks
 * for its URL and its other language versions' URLs several times (tags,
 * hreflang, breadcrumbs, sitemap row, checks), and Craft builds a URL from
 * the site's base URL each time: a quarter of a refresh's time, before.
 *
 * Kept only while the element's URI and site are what they were, and only
 * as long as the element object lives.
 *
 * Craft adds the token of the current request to an address: an admin's
 * token for a site which isn't open yet, for instance. What's stored has to
 * be the address everyone uses.
 */
final class ElementUrls
{
    /** For the uri() of an element query: only elements isPage() says yes to. */
    public const PAGES = ['and', ':notempty:', 'not *#*'];

    /** @var WeakMap<Element, array{?string, ?int, ?string}>|null */
    private static ?WeakMap $urls = null;

    /**
     * Whether an element has a page of its own. One at "faq#shipping" is a
     * place on another page: a browser doesn't ask for what's after the #.
     */
    public static function isPage(ElementInterface $element): bool
    {
        return $element->uri !== null && !str_contains($element->uri, '#');
    }

    public static function of(Element $element): ?string
    {
        self::$urls ??= new WeakMap();
        $cached = self::$urls[$element] ?? null;
        if ($cached !== null && $cached[0] === $element->uri && $cached[1] === $element->siteId) {
            return $cached[2];
        }

        $url = Visitor::hasToken() ? Visitor::of($element->getSite(), static fn(): ?string => $element->getUrl()) : $element->getUrl();
        self::$urls[$element] = [$element->uri, $element->siteId, $url];

        return $url;
    }
}
