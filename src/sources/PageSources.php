<?php

namespace livehand\seo\sources;

use craft\base\Element;

/**
 * The page sources: every other plugin whose pages get defaults by group
 * (see PageSource). known() lists them all, installed or not, for what's
 * registered once (routes, project config handlers, listeners); active()
 * only those whose plugin is installed and enabled.
 */
final class PageSources
{
    /** @var list<class-string<PageSource>> */
    private const SOURCES = [
        CommerceProducts::class,
        CalendarEvents::class,
        CampaignPages::class,
        ShopifyProducts::class,
        DigitalProducts::class,
    ];

    /** @var list<PageSource>|null */
    private static ?array $known = null;

    /** @return list<PageSource> */
    public static function known(): array
    {
        return self::$known ??= array_map(static fn(string $class): PageSource => new $class(), self::SOURCES);
    }

    /** @return list<PageSource> */
    public static function active(): array
    {
        return array_values(array_filter(self::known(), static fn(PageSource $source): bool => $source->isActive()));
    }

    /** The active source an element comes from; null for entries, categories and everything else. */
    public static function forElement(Element $element): ?PageSource
    {
        foreach (self::active() as $source) {
            if (is_a($element, $source->elementType())) {
                return $source;
            }
        }

        return null;
    }

    /** @param class-string $elementType */
    public static function forElementType(string $elementType): ?PageSource
    {
        foreach (self::active() as $source) {
            if (is_a($elementType, $source->elementType(), true)) {
                return $source;
            }
        }

        return null;
    }

    /** The group an element's defaults come from, when a source has it. */
    public static function groupOf(Element $element): ?PageGroup
    {
        return self::forElement($element)?->groupOf($element);
    }

    /** By kind ("productType"), active only. */
    public static function byKind(string $kind): ?PageSource
    {
        foreach (self::active() as $source) {
            if ($source->kind() === $kind) {
                return $source;
            }
        }

        return null;
    }

    /** By sitemap prefix ("products"), active only. */
    public static function byHandle(string $handle): ?PageSource
    {
        foreach (self::active() as $source) {
            if ($source->handle() === $handle) {
                return $source;
            }
        }

        return null;
    }

    /** By defaults screen segment ("product-types"), active only. */
    public static function bySegment(string $segment): ?PageSource
    {
        foreach (self::active() as $source) {
            if ($source->cpSegment() === $segment) {
                return $source;
            }
        }

        return null;
    }

    /** @return list<class-string<Element>> the active sources' element types */
    public static function elementTypes(): array
    {
        return array_map(static fn(PageSource $source): string => $source->elementType(), self::active());
    }

    /** Regex alternatives of every known source's sitemap prefix: "products|events". */
    public static function handlePattern(): string
    {
        return implode('|', array_map(static fn(PageSource $source): string => $source->handle(), self::known()));
    }

    /** Regex alternatives of every known source's defaults segment. */
    public static function segmentPattern(): string
    {
        return implode('|', array_map(static fn(PageSource $source): string => preg_quote($source->cpSegment(), '/'), self::known()));
    }

    /** For tests that install or uninstall a plugin mid-request. */
    public static function forget(): void
    {
        foreach (self::known() as $source) {
            $source->forget();
        }
    }
}
