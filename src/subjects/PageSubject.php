<?php

namespace livehand\seo\subjects;

use craft\models\Site;
use DateTimeImmutable;
use livehand\seo\engine\Document\Image;
use livehand\seo\engine\Subject\Crumb;
use livehand\seo\engine\Subject\Overrides;
use livehand\seo\engine\Subject\Subject;
use livehand\seo\engine\Subject\SubjectKey;
use livehand\seo\services\Defaults;
use Stringable;

/**
 * A page with no element behind it: a template Craft routes to directly
 * (a search page, a home page that isn't an entry) or a custom route. It
 * gets the site's defaults: their title, description, default image and
 * structured data. Its own title is the page's main heading, once the page
 * is made (see Documents::namePage()); without one, the site's title is
 * usually only the site name.
 *
 * A listed one (see services\TemplatePages) can have values of its own on
 * top of those, like an entry's SEO field, and breadcrumbs.
 */
final class PageSubject implements Subject
{
    /**
     * @param string $url the page's URL without its query string
     * @param string $path the path within the site, '' for the home page
     * @param Image|null $image the default image in the site's defaults
     * @param string|null $title the page's main heading, when it's known
     * @param Overrides $overrides what somebody entered for it
     * @param Image|null $ownImage the picture in those
     * @param list<Crumb> $crumbs
     */
    public function __construct(
        private readonly Site $site,
        private readonly string $url,
        private readonly string $path,
        private readonly ?Image $image,
        private readonly ?string $title = null,
        private readonly Overrides $overrides = new Overrides(),
        private readonly ?Image $ownImage = null,
        private readonly array $crumbs = [],
    ) {
    }

    public function key(): SubjectKey
    {
        return new SubjectKey(type: 'page', id: '/' . $this->path, siteId: (string)$this->site->id);
    }

    public function url(): ?string
    {
        return $this->url;
    }

    public function contextKeys(): array
    {
        return [];
    }

    public function value(string $path): string|int|float|bool|Stringable|null
    {
        return match ($path) {
            'title' => $this->title,
            'url' => $this->url,
            'uri' => $this->path,
            default => null,
        };
    }

    public function overrides(): Overrides
    {
        return $this->overrides;
    }

    /** Its own, or a default image chosen in the site's defaults ("asset:{uid}"). */
    public function image(string $ref): ?Image
    {
        return match (true) {
            $ref === $this->overrides->ogImageRef => $this->ownImage,
            str_starts_with($ref, Defaults::IMAGE_REF_ASSET) => $this->image,
            default => null,
        };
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
