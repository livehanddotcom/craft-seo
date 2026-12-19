<?php

namespace livehand\seo\web\twig;

use Craft;
use craft\elements\Asset;
use craft\helpers\Template;
use livehand\seo\engine\Document\Image;
use livehand\seo\engine\Document\PageOverrides;
use livehand\seo\helpers\Assets;
use livehand\seo\helpers\FailSafe;
use livehand\seo\Plugin;
use livehand\seo\subjects\AssetImages;
use livehand\seo\subjects\Lookups;
use Twig\Markup;

class SeoVariable
{
    /** Keys seo.set() accepts. */
    private const KEYS = [
        'title', 'description', 'socialTitle', 'socialDescription',
        'canonical', 'noindex', 'nofollow', 'image',
    ];

    /**
     * The head tags for the current page (on a page with no element, the
     * site's). Using this turns off automatic injection for the request, so
     * tags are never output twice.
     *
     * The HTML was escaped by the core's renderer when it was stored.
     */
    public function head(): Markup
    {
        $documents = Plugin::getInstance()->getDocuments();
        $documents->markHeadRendered();

        return Template::raw(FailSafe::run('the SEO tags', fn() => $documents->currentHeadHtml()) ?? '');
    }

    /**
     * Replace tags for this request only, from a template:
     * {% do seo.set({ title: 'Search: ' ~ q, noindex: true }) %}.
     * A null text value puts the stored one back. Nothing is saved.
     *
     * @param array<string, mixed> $values
     */
    public function set(array $values): void
    {
        $overrides = $this->overrides('seo.set()');

        foreach ($values as $key => $value) {
            if (!in_array($key, self::KEYS, true)) {
                $this->problem(sprintf('seo.set() has no "%s" key. Use one of: %s.', $key, implode(', ', self::KEYS)));
                continue;
            }

            match ($key) {
                'title' => $overrides->setTitle(self::text($value)),
                'description' => $overrides->setDescription(self::text($value)),
                'socialTitle' => $overrides->setSocialTitle(self::text($value)),
                'socialDescription' => $overrides->setSocialDescription(self::text($value)),
                'canonical' => $this->setCanonical($overrides, $value),
                'noindex' => $overrides->setIndexing($value === null ? null : !$value, null),
                'nofollow' => $overrides->setIndexing(null, $value === null ? null : !$value),
                'image' => $overrides->setImage($this->image($value)),
            };
        }
    }

    /**
     * Add a structured-data node to this page's graph:
     * {% do seo.addJsonLd({ '@type': 'Event', name: … }) %}.
     *
     * @param array<string, mixed> $node
     */
    public function addJsonLd(array $node): void
    {
        if (!$this->overrides('seo.addJsonLd()')->addJsonLd($node)) {
            $this->problem('seo.addJsonLd() needs an "@type", and takes at most ' . PageOverrides::MAX_JSON_LD_NODES . ' nodes a page.');
        }
    }

    /** Remove every node of a type from this page's graph: {% do seo.removeJsonLd('BreadcrumbList') %}. */
    public function removeJsonLd(string $type): void
    {
        $this->overrides('seo.removeJsonLd()')->removeJsonLd($type);
    }

    private function overrides(string $call): PageOverrides
    {
        $documents = Plugin::getInstance()->getDocuments();
        if ($documents->isHeadRendered()) {
            // Too late: the template already output {{ seo.head }}.
            $this->problem("{$call} was called after {{ seo.head }} was output, so it has no effect. Call it before.");
        }

        return $documents->overrides();
    }

    private function setCanonical(PageOverrides $overrides, mixed $value): void
    {
        $url = self::text($value);
        if ($url !== null && !preg_match('#^https?://#i', $url)) {
            $this->problem('seo.set() canonical must be a full URL starting with http:// or https://.');
            return;
        }
        $overrides->setCanonical($url);
    }

    /** An Asset (transformed to the social size) or an image URL. */
    private function image(mixed $value): ?Image
    {
        if ($value === null) {
            return null;
        }
        $site = Craft::$app->getSites()->getCurrentSite();
        if ($value instanceof Asset) {
            return AssetImages::image($value, $site, new Lookups());
        }
        $url = self::text($value);
        $url = $url !== null ? Assets::absoluteUrl($url, $site) : null;
        if ($url === null) {
            $this->problem('seo.set() image must be an asset or an image URL.');
            return null;
        }

        return new Image($url);
    }

    private static function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim(is_scalar($value) || $value instanceof \Stringable ? (string)$value : '');

        return $text !== '' ? $text : null;
    }

    /** A template mistake: an error in dev mode, a warning in the log otherwise. */
    private function problem(string $message): void
    {
        if (Craft::$app->getConfig()->getGeneral()->devMode) {
            throw new \InvalidArgumentException($message);
        }
        Craft::warning($message, 'livehand-seo');
    }
}
