<?php

namespace livehand\seo\gql;

use Craft;
use craft\base\ElementInterface;
use GraphQL\Deferred;
use livehand\seo\engine\Document\SeoDocument;
use livehand\seo\helpers\ElementUrls;
use livehand\seo\Plugin;

/**
 * Loads documents for GraphQL. A query for 100 entries asks for 100
 * documents; each is deferred, then all are read in one query (see
 * \livehand\seo\services\Documents::documents()) when the first is
 * needed. Elements asked for after that go into the next batch.
 */
final class DocumentLoader
{
    /** Tags cached GraphQL results that show SEO tags; dropped when they may have changed (see GraphQl). */
    public const CACHE_TAG = 'livehand-seo:graphql';

    private static ?DocumentBatch $open = null;

    /** The element's document, once its batch loads; null for elements without a page. */
    public static function load(ElementInterface $element): ?Deferred
    {
        if ($element->id === null || $element->siteId === null || !ElementUrls::isPage($element)) {
            return null;
        }
        self::tagCachedResult();

        $key = "{$element->id}:{$element->siteId}";
        $batch = self::$open ??= new DocumentBatch();
        $batch->elements[$key] = $element;

        return new Deferred(static function() use ($batch, $key): ?SeoDocument {
            if ($batch->documents === null) {
                if (self::$open === $batch) {
                    self::$open = null;
                }
                $batch->documents = Plugin::getInstance()->getDocuments()->documents(array_values($batch->elements));
            }

            return $batch->documents[$key] ?? null;
        });
    }

    /** Marks the GraphQL result being built as showing SEO tags, for Craft's GraphQL cache. */
    public static function tagCachedResult(): void
    {
        Craft::$app->getElements()->collectCacheTags([self::CACHE_TAG]);
    }
}
