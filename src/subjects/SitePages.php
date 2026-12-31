<?php

namespace livehand\seo\subjects;

/**
 * What a page view needs to know about a site's pages without an entry (see
 * services\TemplatePages): the listed ones with their values, and which
 * others are known. Plain data, cached with PageRules.
 */
final readonly class SitePages
{
    /**
     * @param array<array-key, TemplatePage> $listed by address
     * @param array<array-key, string> $known every known page, listed or not:
     *     its address => TemplatePage::seen()
     * @param list<string> $full templates that have enough pages noted
     * @param bool $isFull whether the site has
     */
    public function __construct(
        public array $listed = [],
        public array $known = [],
        private array $full = [],
        private bool $isFull = false,
    ) {
    }

    /** Whether another page of this template is noted when somebody visits it. */
    public function hasRoomFor(string $template): bool
    {
        return !$this->isFull && !in_array($template, $this->full, true);
    }

    /**
     * The pages above this one, for its breadcrumbs. Null when one of them
     * isn't listed: that may be an entry, and finding out would take a query
     * on every view.
     *
     * @return list<TemplatePage>|null
     */
    public function above(TemplatePage $page): ?array
    {
        $above = [];
        $parts = explode('/', $page->uri);
        for ($i = 1, $n = count($parts); $i < $n; $i++) {
            $listed = $this->listed[implode('/', array_slice($parts, 0, $i))] ?? null;
            if ($listed === null) {
                return null;
            }
            $above[] = $listed;
        }

        return $above;
    }
}
