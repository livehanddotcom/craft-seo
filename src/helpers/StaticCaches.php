<?php

namespace livehand\seo\helpers;

use Craft;
use craft\base\ElementInterface;
use livehand\seo\events\PagesChangedEvent;
use livehand\seo\gql\GraphQl;
use livehand\seo\services\Documents;
use livehand\seo\Plugin;
use Throwable;
use yii\base\Event;
use yii\queue\Queue;

/**
 * Tells static caches (Blitz, or anything listening to
 * Documents::EVENT_AFTER_CHANGE_PAGES) which pages' SEO output changed.
 *
 * The output changes in the background, after the request that caused it:
 * an editor's save, which Blitz refreshes at the end of that request, or
 * a defaults change, which Blitz never hears about. Without this, cached
 * pages keep their old tags until something else clears them.
 *
 * Pages are collected while a batch is stored and announced once it's
 * written (see Inserts::afterWrite()).
 */
final class StaticCaches
{
    /** Blitz queues one refresh job per call to refresh(): at most one per this many pages, plus one at the end of the request. */
    private const BLITZ_REFRESH_EVERY = 10000;

    /** @var array<class-string, array<int, true>> */
    private static array $elementIds = [];

    /** @var array<int, true> */
    private static array $siteIds = [];

    private static int $sinceBlitzRefresh = 0;

    private static bool $refreshingAfterJobs = false;

    /** Notes a page whose stored output changed; announced once the batch is written. */
    public static function changed(ElementInterface $element): void
    {
        if ($element->id === null) {
            return;
        }
        self::$elementIds[$element::class][(int)$element->id] = true;
        self::$siteIds[(int)$element->siteId] = true;
        Inserts::afterWrite('static-caches', [self::class, 'flush']);
    }

    /** Announces the pages collected so far. Never throws: storing tags mustn't fail over a cache. */
    public static function flush(): void
    {
        if (self::$elementIds === []) {
            return;
        }
        $elementIds = array_map(static fn(array $ids): array => array_keys($ids), self::$elementIds);
        $siteIds = array_keys(self::$siteIds);
        self::$elementIds = [];
        self::$siteIds = [];

        try {
            // Cached GraphQL results (Craft's) showing SEO tags.
            GraphQl::invalidateCaches();
            $documents = Plugin::getInstance()->getDocuments();
            if ($documents->hasEventHandlers(Documents::EVENT_AFTER_CHANGE_PAGES)) {
                $documents->trigger(Documents::EVENT_AFTER_CHANGE_PAGES, new PagesChangedEvent([
                    'elementIds' => $elementIds,
                    'siteIds' => $siteIds,
                ]));
            }
            self::blitz($elementIds);
        } catch (Throwable $e) {
            Craft::warning('Couldn’t tell static caches about changed pages: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Pages without an entry whose tags somebody changed (see
     * TemplatePages): there's no element to name, only an address. Never
     * throws: saving mustn't fail over a cache.
     *
     * @param array<int, list<string>> $urls by site ID
     */
    public static function urlsChanged(array $urls): void
    {
        $all = array_merge(...array_values($urls));
        if ($all === []) {
            return;
        }
        try {
            GraphQl::invalidateCaches();
            $documents = Plugin::getInstance()->getDocuments();
            if ($documents->hasEventHandlers(Documents::EVENT_AFTER_CHANGE_PAGES)) {
                $documents->trigger(Documents::EVENT_AFTER_CHANGE_PAGES, new PagesChangedEvent([
                    'urls' => $all,
                    'siteIds' => array_keys($urls),
                ]));
            }
            $blitz = self::activeBlitz();
            if ($blitz !== null) {
                $blitz->refreshCache->refreshCachedUrls($all);
            }
        } catch (Throwable $e) {
            Craft::warning('Couldn’t tell static caches about changed pages: ' . $e->getMessage(), __METHOD__);
        }
    }

    /** Blitz, if it's installed and refreshes its cache by itself. */
    private static function activeBlitz(): ?object
    {
        $class = 'putyourlightson\\blitz\\Blitz';
        if (!class_exists($class) || !Craft::$app->getPlugins()->isPluginEnabled('blitz')) {
            return null;
        }
        $blitz = $class::$plugin ?? null;

        return $blitz !== null && ($blitz->settings->refreshCacheEnabled ?? true) ? $blitz : null;
    }

    /**
     * Blitz refreshes the cached pages that show these elements (listing
     * pages too), at the end of the request, or sooner after many pages.
     *
     * @param array<class-string, list<int>> $elementIds
     */
    private static function blitz(array $elementIds): void
    {
        $blitz = self::activeBlitz();
        if ($blitz === null) {
            return;
        }
        foreach ($elementIds as $elementType => $ids) {
            $blitz->refreshCache->addElementIds($elementType, $ids);
            self::$sinceBlitzRefresh += count($ids);
        }
        if (self::$sinceBlitzRefresh >= self::BLITZ_REFRESH_EVERY) {
            self::refreshBlitz();
        }
        self::refreshBlitzAfterEachJob();
    }

    /**
     * Blitz refreshes at the end of a request, but a queue worker
     * (`queue/listen`, or a daemon running `queue/run --repeat`) runs job
     * after job in one request that never ends. So pages are also handed
     * to Blitz when each job finishes, or fails.
     */
    private static function refreshBlitzAfterEachJob(): void
    {
        if (self::$refreshingAfterJobs) {
            return;
        }
        self::$refreshingAfterJobs = true;
        Event::on(Queue::class, Queue::EVENT_AFTER_EXEC, [self::class, 'refreshBlitz']);
        Event::on(Queue::class, Queue::EVENT_AFTER_ERROR, [self::class, 'refreshBlitz']);
    }

    /** Queues Blitz's refresh of the pages handed to it so far. Never throws. */
    public static function refreshBlitz(): void
    {
        if (self::$sinceBlitzRefresh === 0) {
            return;
        }
        self::$sinceBlitzRefresh = 0;
        $class = 'putyourlightson\\blitz\\Blitz';
        try {
            $class::$plugin?->refreshCache->refresh();
        } catch (Throwable $e) {
            Craft::warning('Couldn’t ask Blitz to refresh changed pages: ' . $e->getMessage(), __METHOD__);
        }
    }
}
