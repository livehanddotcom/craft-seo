<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use LiveHand\Seo\Engine\Site\PagePath;
use LiveHand\Seo\Engine\Subject\Overrides;

/** A page without an entry, as it's stored (see PageList). */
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

    /** seen() for a page which wasn't there */
    public const MISSING = 'missing';

    /** What of() needs */
    public const COLUMNS = ['id', 'siteId', 'uri', 'state', 'template', 'heading', 'own', 'missing', 'name', 'seo'];

    /**
     * @param ?int $id Null until it's stored
     * @param string $uri The address within its site, '' for the home page
     * @param ?string $template The template it was made with, as last seen
     * @param ?string $heading Its main heading, as last seen
     * @param list<string> $own What its template says itself, as last seen: names of Overrides' values, and HIDDEN
     * @param ?string $name What somebody calls it
     * @param Overrides $overrides The values somebody gave it, as in the SEO field
     * @param bool $isMissing Whether the last visitor to see it got "Page not found"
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

    /** @param array<string,mixed> $row Its row in the database */
    public static function of(array $row): self
    {
        $values = json_decode((string)$row['seo'], true);

        return new self((int)$row['id'], (int)$row['siteId'], (string)$row['uri'], (string)$row['state'], $row['template'], $row['heading'],
            (string)$row['own'] === '' ? [] : explode(',', (string)$row['own']), $row['name'], Overrides::fromArray(is_array($values) ? $values : []), (bool)$row['missing']);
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
     * What it's called, in its title and in the breadcrumbs of the pages below it. Null
     * for the home page, which has the site's name.
     *
     * @param ?string $heading Its main heading on this view, when it's known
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
