<?php

namespace livehand\seo\services;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\elements\Asset;
use craft\helpers\ElementHelper;
use craft\helpers\Queue;
use livehand\seo\db\Table;
use livehand\seo\helpers\Inserts;
use livehand\seo\jobs\RefreshDependents;
use livehand\seo\Plugin;
use yii\base\Application;
use yii\base\Component;
use yii\queue\cli\Queue as CliQueue;

/**
 * What each stored document was built from, so changes there refresh it.
 *
 * A document records keys while it's resolved (see ElementSubject):
 *
 *   element:{id}           another element it shows: a parent page in its
 *                          breadcrumbs, its social image (an asset)
 *   uri:{siteId}:{uri}     a parent address it checked for a page, found or
 *                          not, so a page created there joins the breadcrumbs
 *   video:{key}            a YouTube, Vimeo, Wistia or Loom video in its content, so its
 *                          details arriving (see Videos) describe it
 *
 * When an element is saved, deleted or restored, every document that
 * recorded it (by ID, or by its address in that site) is queued again.
 * Only stored documents record keys; previews don't.
 */
class Dependencies extends Component
{
    public static function elementKey(int $elementId): string
    {
        return "element:{$elementId}";
    }

    public const VIDEO_PREFIX = 'video:';

    public static function videoKey(string $videoKey): string
    {
        return self::VIDEO_PREFIX . $videoKey;
    }

    /**
     * Above this many pages, the pages showing a change are refreshed by a
     * background job that walks them (see RefreshDependents), not queued
     * from the request that made the change.
     */
    public const MAX_DIRECT = 500;

    /** How long an element's fingerprint is kept (see changedForDependents()). */
    private const FINGERPRINT_TTL = 30 * 24 * 3600;

    /** @var array<string, true> keys that changed in this request, queued once at its end */
    private array $changed = [];

    private bool $flushRegistered = false;

    /**
     * Queues every document that recorded one of these keys, at the end of
     * the request (or before a queue worker's next job): a request that
     * saves many elements runs one lookup, not one per save.
     *
     * @param list<string> $keys
     */
    public function queueDependents(array $keys): void
    {
        foreach ($keys as $key) {
            $this->changed[$key] = true;
        }
        if ($keys !== [] && !$this->flushRegistered) {
            $this->flushRegistered = true;
            Craft::$app->on(Application::EVENT_AFTER_REQUEST, fn() => $this->flush());
            // Before a queue run in this process reserves its next job (see Documents::push()).
            Craft::$app->getQueue()->on(CliQueue::EVENT_WORKER_LOOP, fn() => $this->flush());
        }
    }

    /** Queues the documents that show what changed in this request. */
    public function flush(): void
    {
        if ($this->changed === []) {
            return;
        }
        $keys = array_keys($this->changed);
        $this->changed = [];
        $documents = Plugin::getInstance()->getDocuments();
        foreach (array_chunk($keys, 500) as $chunk) {
            $rows = (new Query())->select(['elementId', 'siteId'])->distinct()->from(Table::DEPENDENCIES)
                ->where(['dependency' => $chunk])->limit(self::MAX_DIRECT + 1)->all();
            if (count($rows) > self::MAX_DIRECT) {
                // A parent page or image many pages show: walked in the background.
                Queue::push(new RefreshDependents(['keys' => $chunk]));
                continue;
            }
            foreach ($rows as $row) {
                $documents->queueOne((int)$row['elementId'], (int)$row['siteId']);
            }
        }
        $documents->flushQueued();
    }

    public static function uriKey(int $siteId, string $uri): string
    {
        return "uri:{$siteId}:{$uri}";
    }

    /**
     * Replaces the keys recorded for one document.
     *
     * @param list<string> $keys
     * @param list<string>|null $existing the keys stored now, if already loaded
     */
    public function store(int $elementId, int $siteId, array $keys, ?array $existing = null): void
    {
        $keys = array_values(array_unique(array_filter($keys, static fn(string $key): bool => strlen($key) <= 255)));
        $where = ['elementId' => $elementId, 'siteId' => $siteId];
        $existing ??= (new Query())->select(['dependency'])->from(Table::DEPENDENCIES)->where($where)->column();

        $stale = array_diff($existing, $keys);
        if ($stale !== []) {
            Inserts::delete(Table::DEPENDENCIES, $where + ['dependency' => array_values($stale)]);
        }
        $new = array_diff($keys, $existing);
        if ($new !== []) {
            Inserts::addMany(
                Table::DEPENDENCIES,
                ['elementId', 'siteId', 'dependency'],
                array_map(static fn(string $key): array => [$elementId, $siteId, $key], array_values($new)),
                // Another request may store the same page at the same time.
                ignoreDuplicates: true,
            );
        }
    }

    /**
     * Queues every document that recorded this element, or its address in
     * the site it was saved in. Craft fires save events once per site
     * while propagating, so each site's address is checked.
     *
     * Returns whether it changed in a way other pages or reports could
     * show (title, address, status; for an asset its file and alt text).
     */
    public function handleChanged(ElementInterface $element, bool $always = false): bool
    {
        if (!$element instanceof Element || $element->id === null || ElementHelper::isDraftOrRevision($element)) {
            return false;
        }
        // Saved without a change other pages show (a field only it shows): nothing to refresh.
        if (!$this->changedForDependents($element) && !$always) {
            return false;
        }

        $keys = [self::elementKey((int)$element->id)];
        if ($element->siteId !== null && $element->uri !== null && $element->uri !== '') {
            $keys[] = self::uriKey((int)$element->siteId, $element->uri);
        }
        $this->queueDependents($keys);

        return true;
    }

    /**
     * Whether the element changed in a way the pages that show it would
     * show: its title, address or status, and for an asset its file, alt
     * text, size and focal point. Compared with its fingerprint from the
     * last time it was saved; with none (a first save, a cleared cache), it
     * counts as changed.
     */
    private function changedForDependents(Element $element): bool
    {
        // The UID: after a database is restored or replaced, a new element
        // can have the ID of one the cache still remembers.
        $parts = [$element->uid, (string)$element, $element->title, $element->uri, $element->slug, $element->getStatus(), $element->enabled, $element->getEnabledForSite(), $element->trashed];
        if ($element instanceof Asset) {
            array_push($parts, $element->alt, $element->filename, $element->folderId, $element->width, $element->height, $element->getFocalPoint(), $element->size, $element->dateModified?->getTimestamp());
        }
        $fingerprint = md5(serialize($parts));
        $cache = Craft::$app->getCache();
        $key = "livehand-seo:dependents:{$element->id}:{$element->siteId}";
        if ($cache->get($key) === $fingerprint) {
            // Unchanged (a resave, a field only this page shows): no write.
            return false;
        }
        $cache->set($key, $fingerprint, self::FINGERPRINT_TTL);

        return true;
    }
}
