<?php

declare(strict_types=1);

namespace LiveHand\Seo\Api;

use CraftCms\Cms\Entry\Elements\Entry;
use GraphQL\Deferred;
use LiveHand\Seo\Engine\Document\SeoDocument;
use LiveHand\Seo\Publishing\Documents;
use LiveHand\Seo\Publishing\Output;
use LiveHand\Seo\Publishing\Pages;
use LiveHand\Seo\Publishing\PageCache;
use LiveHand\Seo\Publishing\Views;

/** Defer sibling fields until all the requested element and site IDs are known. */
final class DocumentLoader
{
    private ?DocumentBatch $open = null;

    /** The element's document, once its batch loads; null for elements without a page. */
    public function load(Entry $element): ?Deferred
    {
        if ($element->id === null || $element->siteId === null || !Pages::isPage($element)) {
            return null;
        }
        PageCache::collect([PageCache::page($element->id), PageCache::site($element->siteId)], $element);

        $key = "{$element->id}:{$element->siteId}";
        $batch = $this->open ??= new DocumentBatch();
        $batch->elements[$key] = $element;

        return new Deferred(function () use ($batch, $key): ?SeoDocument {
            if ($batch->documents === null) {
                if ($this->open === $batch) {
                    $this->open = null;
                }
                $batch->documents = self::documents($batch);
            }

            return $batch->documents[$key] ?? null;
        });
    }

    /** @return array<string,SeoDocument> */
    private static function documents(DocumentBatch $batch): array
    {
        $public = array_filter($batch->elements, Pages::isPublic(...));
        $drafts = array_filter(array_diff_key($batch->elements, $public), Pages::isDraft(...));
        $documents = new Documents();

        return array_map(Output::forEnvironment(...), Views::documents($public)
            + array_map(static fn (Entry $entry) => $documents->resolve($documents->page($entry))->document, $drafts));
    }

    /** Marks the GraphQL result being built as showing SEO tags, for Craft's GraphQL cache. */
    public static function tagCachedResult(int $site): void
    {
        PageCache::collect([PageCache::page(0), PageCache::site($site)]);
    }
}
