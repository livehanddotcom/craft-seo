<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Site\Data\Site;
use DateTimeImmutable;
use LiveHand\Seo\Engine\Document\Image;
use LiveHand\Seo\Engine\Subject\Crumb;
use LiveHand\Seo\Engine\Subject\Overrides;
use LiveHand\Seo\Engine\Subject\Subject;
use LiveHand\Seo\Engine\Subject\SubjectKey;

/**
 * A page with no element behind it: a template Craft routes to directly
 * (a search page, a home page that isn't an entry) or a custom route. It
 * gets the site's defaults: their title, description, default image and
 * structured data. Its own title is the page's main heading, once the page
 * is rendered (see Output). Without one, the site's title is usually only
 * the site name.
 *
 * A listed one (see PageList) can have values of its own on top of those,
 * like an entry's SEO field, and breadcrumbs.
 */
final class PageSubject implements Subject
{
    /** Whether the site's defaults use the address themselves, as in {uri|upper} */
    public bool $usesAddress = false;

    /**
     * @param string $url the page's URL without its query string
     * @param string $path the path within the site, '' for the home page
     * @param string|null $title the page's main heading, when it's known
     * @param Overrides $overrides what somebody entered for it
     * @param list<Crumb> $crumbs
     */
    public function __construct(
        private readonly Site $site,
        private readonly string $url,
        private readonly string $path,
        private readonly Lookups $lookups,
        private readonly ?string $title = null,
        private readonly Overrides $overrides = new Overrides(),
        private readonly array $crumbs = [],
    ) {
    }

    public function key(): SubjectKey
    {
        return new SubjectKey(type: 'page', id: '/' . $this->path, siteId: (string)$this->site->id);
    }

    public function url(): string
    {
        return $this->url;
    }

    public function contextKeys(): array
    {
        return [];
    }

    public function value(string $path): ?string
    {
        if ($path !== 'url' && $path !== 'uri') {
            return $path === 'title' ? $this->title : null;
        }
        $this->usesAddress = true;

        return $path === 'url' ? $this->url : $this->path;
    }

    public function overrides(): Overrides
    {
        return $this->overrides;
    }

    /** Its own (an asset's ID), or a default image chosen in the site's defaults ("asset:{uid}"). */
    public function image(string $ref): ?Image
    {
        $asset = match (true) {
            $ref === $this->overrides->ogImageRef => ctype_digit($ref) ? $ref : null,
            str_starts_with($ref, Defaults::IMAGE_REF_ASSET) => substr($ref, strlen(Defaults::IMAGE_REF_ASSET)),
            default => null,
        };

        return $asset === null ? null : $this->lookups->socialImage($asset, $this->site);
    }

    public function localizations(): array
    {
        return [];
    }

    public function lastModified(): ?DateTimeImmutable
    {
        return null;
    }

    public function published(): ?DateTimeImmutable
    {
        return null;
    }

    public function authors(): array
    {
        return [];
    }

    public function breadcrumbs(): array
    {
        return $this->crumbs;
    }

    public function isLive(): bool
    {
        return true;
    }
}
