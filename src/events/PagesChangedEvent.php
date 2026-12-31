<?php

namespace livehand\seo\events;

use yii\base\Event;

/**
 * Pages whose SEO output (tags, structured data) changed: after a save, a
 * defaults change, a plugin update or a change to something they show.
 * Static caches holding these pages are out of date.
 *
 * Triggered on the Documents service once the new output is stored:
 *
 * ```php
 * Event::on(Documents::class, Documents::EVENT_AFTER_CHANGE_PAGES, function(PagesChangedEvent $event) {
 *     foreach ($event->elementIds as $elementType => $ids) { … }
 *     foreach ($event->urls as $url) { … }
 * });
 * ```
 */
class PagesChangedEvent extends Event
{
    /** @var array<class-string, list<int>> element IDs by element type */
    public array $elementIds = [];

    /** @var list<string> the addresses of changed pages without an entry */
    public array $urls = [];

    /** @var list<int> the sites the changed pages are in */
    public array $siteIds = [];
}
