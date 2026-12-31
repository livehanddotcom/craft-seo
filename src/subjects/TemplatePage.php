<?php

namespace livehand\seo\subjects;

use livehand\seo\engine\Site\PagePath;
use livehand\seo\engine\Subject\Overrides;

/**
 * A page without an entry, as it's stored (see services\TemplatePages).
 * Plain data, so it can be cached with what the pages of its site share.
 */
final readonly class TemplatePage
{
    /** Somebody visited it, and nobody has said yet whether it belongs in search. */
    public const FOUND = 'found';
    /** It belongs in search: in the sitemap, the checks and breadcrumbs, with values of its own. */
    public const LISTED = 'listed';
    /** It doesn't, and nobody wants to be asked again. */
    public const IGNORED = 'ignored';

    /** One of $own: the template keeps the page out of search. */
    public const HIDDEN = 'hidden';

    /** seen() for a page that wasn't there. */
    public const MISSING = 'missing';

    /**
     * @param int|null $id null until it's stored
     * @param string $uri the address within its site, "" for the home page
     * @param string|null $template the template it was made with, as last seen
     * @param string|null $heading its main heading, as last seen
     * @param list<string> $own what its template says itself, as last seen: names of Overrides' values, and HIDDEN
     * @param string|null $name what somebody calls it
     * @param Overrides $overrides the values somebody gave it, as in the SEO field
     * @param bool $isMissing whether the last visitor to see it got "Page not found"
     */
    public function __construct(
        public ?int $id,
        public int $siteId,
        public string $uri,
        public string $state = self::FOUND,
        public ?string $template = null,
        public ?string $heading = null,
        public array $own = [],
        public ?string $name = null,
        public Overrides $overrides = new Overrides(),
        public bool $isMissing = false,
    ) {
    }

    /** The same page with other values, such as those somebody is entering. */
    public function with(?string $name, Overrides $overrides): self
    {
        return new self($this->id, $this->siteId, $this->uri, $this->state, $this->template, $this->heading, $this->own, $name, $overrides, $this->isMissing);
    }

    public function isHome(): bool
    {
        return $this->uri === '';
    }

    /** Whether its template keeps it out of search, whatever is entered here. */
    public function isHiddenByTemplate(): bool
    {
        return in_array(self::HIDDEN, $this->own, true);
    }

    /**
     * What it's called, in its title and in the breadcrumbs of the pages
     * below it. Null for the home page, which has the site's name.
     *
     * @param string|null $heading its main heading on this view, when it's known
     */
    public function label(?string $heading = null): ?string
    {
        return $this->isHome() ? null : $this->name ?? $heading ?? $this->heading ?? PagePath::name($this->uri);
    }

    /** What was last seen at its address, to notice when that changes. */
    public function seen(): string
    {
        return $this->isMissing ? self::MISSING : self::fingerprint($this->template, $this->heading, $this->own);
    }

    /** The same for a page as it's seen now. */
    public static function fingerprint(?string $template, ?string $heading, array $own): string
    {
        sort($own);

        return hash('xxh32', implode("\0", [(string)$template, (string)$heading, ...$own]));
    }
}
