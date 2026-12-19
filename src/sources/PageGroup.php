<?php

namespace livehand\seo\sources;

/**
 * One group of a page source's pages: a Commerce product type, a Calendar
 * calendar. Its pages share its defaults, its sitemap file and its place in
 * the bulk editor, the way an entry type's or category group's do.
 *
 * $model is the other plugin's own object (ProductType, CalendarModel).
 * Only the source that made it reads it.
 */
final class PageGroup
{
    public function __construct(
        public readonly PageSource $source,
        public readonly int $id,
        public readonly string $uid,
        public readonly string $handle,
        public readonly string $name,
        public readonly object $model,
    ) {
    }

    /** Trace label of its defaults layer, e.g. "Product type defaults: Mugs". */
    public function layerName(): string
    {
        return "{$this->source->groupLabel()} defaults: {$this->name}";
    }

    /** Its defaults screen in the control panel. */
    public function defaultsUrl(): string
    {
        return 'livehand/seo/defaults/' . $this->source->cpSegment() . '/' . $this->id;
    }

    /** Its defaults, as stored in project config. */
    public function configPath(): string
    {
        return '.' . $this->source->configKey() . '.' . $this->uid;
    }
}
