<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use LiveHand\Seo\Engine\Checks\PageChecks;
use LiveHand\Seo\Engine\Document\SeoDocument;
use LiveHand\Seo\Engine\Markdown\MarkdownPage;
use LiveHand\Seo\Engine\Render\HtmlHeadRenderer;
use LiveHand\Seo\Engine\Resolve\Resolution;
use LiveHand\Seo\Engine\Sitemap\SitemapPolicy;
use LiveHand\Seo\Engine\Sitemap\SitemapXml;
use LiveHand\Seo\Feature;

/** Everything one page of one site publishes. Made the same way whether it's stored or shown at once. */
final class Rendered
{
    public readonly SeoDocument $document;
    private ?string $head = null;
    private ?string $json = null;

    public function __construct(
        public readonly Page $page,
        private readonly Resolution $resolution,
        public readonly string $contentHash,
        public readonly ?MarkdownPage $text,
        private readonly bool $isExcluded,
    ) {
        $this->document = $resolution->document;
    }

    /** The finished tags, as production serves them. */
    public function head(): string
    {
        return $this->head ??= self::html($this->document, $this->text !== null, (string)$this->page->url());
    }

    public static function html(SeoDocument $document, bool $hasText, string $url): string
    {
        $html = (new HtmlHeadRenderer())->render($document);
        if ($hasText && Rules::hasMarkdown()) {
            $html .= "\n".'<link rel="alternate" type="text/markdown" href="'.e(Markdown::markdownUrl($url)).'">';
        }
        return $html;
    }

    /** What the tags are made of, for a page which changes them. */
    public function data(): array
    {
        return $this->document->toArray() + ($this->text ? ['_text' => true] : []);
    }

    /**
     * The page's row without its compressed columns, its findings by check ID and
     * the things it depends on.
     *
     * @param string $policy The rules the text was made with, see Rules::text()
     * @return array{array<string,mixed>, array<string,array<string,string>>, list<string>}
     */
    public function rows(string $policy): array
    {
        $url = (string)$this->page->url();
        $modified = $this->page->lastModified();
        $images = $this->page->contentImages();
        $row = SitemapPolicy::rowFor($this->document, $url, $this->isExcluded, $modified, Feature::VideoSitemap->enabled(), $images);
        $this->json ??= Pages::encode($this->data());
        $text = $this->text ? Pages::encode((array)$this->text) : null;
        $findings = $this->findings($url);
        $dependencies = array_values(array_filter(array_map(strval(...), array_keys($this->page->dependencies)),
            static fn (string $key) => strlen($key) <= 100));
        sort($dependencies, SORT_STRING);
        $page = [
            'url' => $url,
            'slug' => Pages::slug($this->page->entry),
            'indexable' => SitemapPolicy::rowFor($this->document, $url) !== null,
            'listed' => $row !== null,
            'lastModified' => Pages::date($modified),
            'contentHash' => $this->contentHash,
            'titleKey' => PageChecks::duplicateKey($this->document->title),
            'descriptionKey' => PageChecks::duplicateKey($this->document->description),
            'policy' => $text === null ? null : $policy,
            'sitemap' => $row ? SitemapXml::url($row) : null,
        ];
        return [
            $page + [
                'source' => Pages::date($this->page->entry->dateUpdated),
                'served' => hash('xxh128', $this->head()."\0".$this->json),
                'rest' => hash('xxh128', serialize([$page, $text, $findings, $dependencies])),
            ],
            $findings,
            $dependencies,
        ];
    }

    /** Compressed only for a write. Nearly every page the daily check renders is unchanged. */
    public function packedTags(): array
    {
        return ['head' => Pages::pack($this->head()), 'document' => Pages::pack($this->json ??= Pages::encode($this->data()))];
    }

    public function packedText(): array
    {
        return ['text' => $this->text ? Pages::pack(Pages::encode((array)$this->text)) : null];
    }

    /** @return array<string,array<string,string>> By check ID. */
    private function findings(string $url): array
    {
        if (!Feature::LocalChecks->enabled()) {
            return [];
        }
        $findings = [];
        $fields = (new Defaults())->emptyFields($this->page->entry, $this->document);
        foreach (PageChecks::run($this->resolution, $url, $this->page->altGaps(), $fields) as $finding) {
            $findings[$finding->id] = [
                'severity' => $finding->severity->value, 'evidence' => $finding->evidence->value,
                'effort' => $finding->effort->value, 'payload' => json_encode($finding->data, JSON_THROW_ON_ERROR),
            ];
        }
        ksort($findings);
        return $findings;
    }
}
