<?php

namespace livehand\seo\subjects;

use craft\models\Site;
use DateTimeImmutable;
use livehand\seo\engine\Document\Image;
use livehand\seo\engine\Subject\Overrides;
use livehand\seo\engine\Subject\Subject;
use livehand\seo\engine\Subject\SubjectKey;
use livehand\seo\services\Defaults;
use Stringable;

/**
 * A page with no element behind it: a template Craft routes to directly
 * (a search page, a home page that isn't an entry) or a custom route. It
 * gets the site's defaults: their title with no page title (usually the
 * site name), description, default image and structured data.
 */
final class PageSubject implements Subject
{
    /**
     * @param string $url the page's URL without its query string
     * @param string $path the path within the site, '' for the home page
     */
    public function __construct(
        private readonly Site $site,
        private readonly string $url,
        private readonly string $path,
        private readonly Lookups $lookups,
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
            'url' => $this->url,
            'uri' => $this->path,
            default => null,
        };
    }

    public function overrides(): Overrides
    {
        return new Overrides();
    }

    /** Only a default image chosen in the site's defaults ("asset:{uid}"). */
    public function image(string $ref): ?Image
    {
        if (!str_starts_with($ref, Defaults::IMAGE_REF_ASSET)) {
            return null;
        }
        $asset = AssetImages::find(substr($ref, strlen(Defaults::IMAGE_REF_ASSET)), (int)$this->site->id, $this->lookups);

        return $asset !== null ? AssetImages::image($asset, $this->site, $this->lookups) : null;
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
        return [];
    }

    public function isLive(): bool
    {
        return true;
    }
}
