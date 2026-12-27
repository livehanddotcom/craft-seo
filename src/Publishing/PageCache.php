<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\HttpCache\HttpCacheManager;
use Illuminate\Support\Facades\DB;

final class PageCache
{
    /** Cloudflare accepts no more in one request, and Craft sends one for each invalidation. */
    private const TAGS = 30;

    public static function collect(array $tags, ?ElementInterface $element = null): void
    {
        $collector = app(CacheDependencyCollector::class);
        $collector->addTags($tags);
        if ($element) {
            $collector->addElement($element);
        }
    }

    /** On everything which shows an entry's SEO tags. 0 stands for the pages without an entry. */
    public static function page(int $id): string
    {
        return "livehand-seo:page:$id";
    }

    public static function site(int $id): string
    {
        return "livehand-seo:site:$id";
    }

    public static function expire(): void
    {
        app(CacheDependencyCollector::class)->expireNow();
    }

    /** Whether a {% cache %} tag is being rendered, and not just the page. */
    public static function isInTag(): bool
    {
        $open = app(CacheDependencyCollector::class)->current();

        return $open !== null && !app(ResponseCacheability::class)->isResponseCollection($open);
    }

    public static function purge(array $tags): void
    {
        DB::afterCommit(static fn () => FailSafe::run(static function () use ($tags) {
            foreach (array_chunk($tags, self::TAGS) as $chunk) {
                app(CacheInvalidator::class)->invalidateTags($chunk);
            }
        }));
    }

    /** Work outside a request has to send its purges itself. */
    public static function send(): void
    {
        app(CacheInvalidator::class)->invalidatePendingTags();
        if (class_exists(HttpCacheManager::class)) {
            app(HttpCacheManager::class)->sendInvalidations();
        }
    }
}
