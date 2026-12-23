<?php

namespace livehand\seo\services;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\controllers\TemplatesController;
use craft\elements\Address;
use craft\elements\Asset;
use craft\elements\db\ElementQueryInterface;
use craft\elements\Entry;
use craft\elements\User;
use craft\fields\ContentBlock;
use craft\fields\data\LinkData;
use craft\fields\data\MultiOptionsFieldData;
use craft\fields\data\SingleOptionFieldData;
use craft\fields\Date as DateField;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\fields\Table;
use craft\fields\Time as TimeField;
use craft\db\Query;
use craft\helpers\MoneyHelper;
use craft\htmlfield\HtmlFieldData;
use craft\models\Site;
use craft\web\Request;
use craft\web\Response;
use DateTime;
use DateTimeInterface;
use Illuminate\Support\Collection;
use IntlDateFormatter;
use livehand\seo\db\Table as SeoTable;
use livehand\seo\engine\Markdown\HtmlToMarkdown;
use livehand\seo\engine\Markdown\MarkdownPage;
use livehand\seo\engine\Markdown\MarkdownText;
use livehand\seo\engine\Document\SeoDocument;
use livehand\seo\engine\Schema\StoreOffer;
use livehand\seo\Feature;
use livehand\seo\fields\SeoField;
use livehand\seo\helpers\Assets;
use livehand\seo\helpers\Conditional;
use livehand\seo\helpers\Dates;
use livehand\seo\helpers\ElementUrls;
use livehand\seo\helpers\FieldPath;
use livehand\seo\helpers\LivePages;
use livehand\seo\helpers\Names;
use livehand\seo\helpers\RichText;
use livehand\seo\helpers\Visitor;
use livehand\seo\Plugin;
use livehand\seo\sources\PageSources;
use livehand\seo\subjects\ElementSubject;
use livehand\seo\engine\Document\Robots;
use Money\Money;
use Throwable;
use yii\base\ActionEvent;
use yii\base\Component;
use yii\web\HttpException;

/**
 * Markdown versions of pages, for AI tools: the page's title, description
 * and fields as Markdown (rich text converted, Matrix and Neo blocks in order,
 * related entries as links, images with their alt text), made from the
 * element, not scraped from its HTML.
 *
 *   /blog/hello-world.md     the page at /blog/hello-world
 *   /index.html.md           the home page (and /about/index.html.md for /about/)
 *
 * Each page links to its version with <link rel="alternate"
 * type="text/markdown">. A request for the page itself that prefers
 * text/markdown (its Accept header) gets it too, when that's turned on.
 * Markdown responses have a canonical Link header pointing at the page. At a
 * `.md` address they're also sent with `X-Robots-Tag: noindex`, so they don't
 * compete with the page in search results.
 *
 * `.md` addresses are answered only where Craft would show a 404, so they
 * never hide a page, route or template of the site's own.
 */
class Markdown extends Component
{
    /** How deep Matrix blocks inside Matrix blocks are followed. */
    private const MAX_DEPTH = 3;

    public function isServing(): bool
    {
        $plugin = Plugin::getInstance();

        return $plugin->getSettings()->markdownPages && $plugin->hasFeature(Feature::MarkdownEndpoints);
    }

    /**
     * Whether the element's page has a Markdown version: a live page Craft
     * renders with a template, that search engines may index, that isn't
     * paywalled, and that its defaults don't leave out. A Markdown version
     * is built from fields, not by rendering the template, so it would give
     * anyone what the page shows only to some (subscribers, members). For
     * the same reason it's made only from fields someone chose, and a type
     * of page with none chosen has no version (see FullText).
     *
     * @param SeoDocument|null $document the page's document as stored, if
     *     already loaded (see Documents::documents())
     */
    public function hasMarkdown(ElementInterface $element, ?SeoDocument $document = null, bool $checkLive = true): bool
    {
        if (!$element instanceof Element
            || !Plugin::getInstance()->getDocuments()->shouldHaveDocument($element)
            || !in_array($element->getStatus(), [Element::STATUS_ENABLED, Entry::STATUS_LIVE], true)
            || ElementUrls::of($element) === null
            || $element->getRoute() === null
            || !Plugin::getInstance()->getFullText()->covers($element)) {
            return false;
        }
        $defaults = Plugin::getInstance()->getDefaults();
        if ($defaults->excludesFromMarkdown($element) || $defaults->paywall($element) !== null) {
            return false;
        }
        $document ??= Plugin::getInstance()->getDocuments()->documents([$element], false)["{$element->id}:{$element->siteId}"] ?? null;

        if ($document === null || !$document->robots->index) {
            return false;
        }
        if (!$checkLive) {
            return true;
        }

        // Two saves within one database second can change access. Read just
        // the indexing switches, in layer order, without resolving whole pages.
        $noindex = (new ElementSubject($element, indexabilityOnly: true))->overrides()->noindex
            ?? $defaults->typeDefaults($element)['noindex']
            ?? $defaults->effectiveSiteDefaults($element->getSite())['noindex'] ?? false;
        $robots = new Robots(index: !$noindex);
        $parts = parse_url((string)ElementUrls::of($element));
        if ($parts === false) {
            return false;
        }
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $rule = Plugin::getInstance()->getCrawl()->robotsHeaderRules()->robotsFor($path, $robots);

        return ($rule[0] ?? $robots)->index;
    }

    /** The address of a page's Markdown version. */
    public static function markdownUrl(string $url): string
    {
        $cut = strcspn($url, '?#');
        $path = substr($url, 0, $cut);
        // Addresses ending in "/" name a folder: its index (as llmstxt.org suggests).
        $path = str_ends_with($path, '/') ? $path . 'index.html.md' : $path . '.md';

        return $path . substr($url, $cut);
    }

    /** The tag that points a page to its Markdown version, or '' if it has none. */
    public function alternateLink(ElementInterface $element, ?SeoDocument $document = null): string
    {
        if (!$element instanceof Element || !$this->isServing() || !$this->hasMarkdown($element, $document, false)) {
            return '';
        }
        $href = htmlspecialchars(self::markdownUrl((string)ElementUrls::of($element)), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');

        return '<link rel="alternate" type="text/markdown" href="' . $href . '">';
    }

    /** The page as Markdown. */
    public function render(Element $element): string
    {
        return $this->page($element)->toMarkdown();
    }

    /** @param SeoDocument|null|false $document its stored document, if already loaded (false: not loaded) */
    public function page(Element $element, SeoDocument|null|false $document = false): MarkdownPage
    {
        $url = (string)ElementUrls::of($element);
        if ($document === false) {
            $document = Plugin::getInstance()->getDocuments()->document($element);
        }
        $title = trim((string)$element->title);

        // Kept for everyone who asks later, whoever is the first.
        return Visitor::of($element->getSite(), fn(): MarkdownPage => new MarkdownPage(
            $title !== '' ? $title : (string)$document?->title,
            $url,
            (string)$document?->description,
            $this->facts($element),
            [...$this->contentBlocks($element, $url), ...$this->blocks($element, $url, 0)],
        ));
    }

    /**
     * @return list<string> the main text its page source keeps outside
     *                      custom fields, as Markdown (none for most pages)
     */
    private function contentBlocks(Element $element, string $url): array
    {
        if (!Plugin::getInstance()->getFullText()->allows($element, FullText::CONTENT)) {
            return [];
        }
        try {
            $html = PageSources::forElement($element)?->contentHtml($element);
            $block = $html !== null ? trim(HtmlToMarkdown::convert($html, $url, 2)) : '';
        } catch (Throwable $e) {
            Craft::warning("Couldn’t write the main text of element {$element->id} as Markdown: " . $e->getMessage(), __METHOD__);

            return [];
        }

        return $block !== '' ? [$block] : [];
    }

    /**
     * Answers a `.md` address with its page's Markdown version, where Craft
     * is about to show a 404 (see the class comment).
     */
    public function handleNotFound(Throwable $exception): void
    {
        $notFound = $exception instanceof HttpException ? $exception : $exception->getPrevious();
        if (!$notFound instanceof HttpException || $notFound->statusCode !== 404 || !$this->isServing()) {
            return;
        }
        $request = Craft::$app->getRequest();
        if (!$request instanceof Request || !$request->getIsSiteRequest() || $request->getIsActionRequest()
            || $request->getIsPreview() || !in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return;
        }
        $element = $this->pageAt($request->getPathInfo(), (int)Craft::$app->getSites()->getCurrentSite()->id);
        if ($element === null) {
            return;
        }

        $response = Craft::$app->getResponse();
        // The HTML page is what search results show. Its own address never says this.
        $response->getHeaders()->set('X-Robots-Tag', 'noindex');
        $this->respond($response, $element);
        Craft::$app->end();
    }

    /** The page whose Markdown version is at a `.md` path, or null if there's none. */
    public function pageAt(string $path, int $siteId): ?Element
    {
        $uri = $this->isServing() ? self::pageUri($path) : null;
        if ($uri === null) {
            return null;
        }
        $element = Craft::$app->getElements()->getElementByUri($uri === '' ? Element::HOMEPAGE_URI : $uri, $siteId);

        return $element instanceof Element && $this->hasMarkdown($element) ? $element : null;
    }

    /**
     * Serves a page's Markdown version in place of its HTML when the
     * request prefers text/markdown (and that's turned on). Either way the
     * page then varies by Accept, so caches keep the two apart.
     */
    public function negotiate(ActionEvent $event): void
    {
        if ($event->action->id !== 'render' || !$event->action->controller instanceof TemplatesController
            || !$this->isServing() || !Plugin::getInstance()->getSettings()->markdownAcceptHeader) {
            return;
        }
        $request = Craft::$app->getRequest();
        if (!$request instanceof Request || !$request->getIsSiteRequest() || $request->getIsPreview()
            || $request->getToken() !== null || !in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return;
        }
        $element = Craft::$app->getUrlManager()->getMatchedElement();
        $wantsMarkdown = self::prefersMarkdown($request);
        // Loaded once: the page's head tags read the same document.
        if (!$element instanceof Element || !$this->hasMarkdown($element, Plugin::getInstance()->getDocuments()->storedForView($element), $wantsMarkdown)) {
            return;
        }

        $response = Craft::$app->getResponse();
        $response->getHeaders()->add('Vary', 'Accept');
        if ($wantsMarkdown) {
            $this->respond($response, $element);
            $event->isValid = false;
        }
    }

    /**
     * The page URI a `.md` path names ("blog/post.md" → "blog/post",
     * "index.html.md" → the home page), or null for any other path.
     */
    public static function pageUri(string $path): ?string
    {
        $path = trim($path, '/');
        if (!str_ends_with(strtolower($path), '.md')) {
            return null;
        }
        $path = substr($path, 0, -3);
        foreach (['index.html', 'index'] as $index) {
            if (strtolower($path) === $index) {
                return '';
            }
            if (str_ends_with(strtolower($path), '/' . $index)) {
                return substr($path, 0, -strlen($index) - 1);
            }
        }

        return $path !== '' ? $path : null;
    }

    private static function prefersMarkdown(Request $request): bool
    {
        $types = array_keys($request->getAcceptableContentTypes());

        return in_array($types[0] ?? null, ['text/markdown', 'text/x-markdown'], true);
    }

    private function respond(Response $response, Element $element): void
    {
        [$canonical, $markdown] = $this->cached($element);

        $response->format = Response::FORMAT_RAW;
        $response->setStatusCode(200);
        $response->getHeaders()
            ->set('Content-Type', 'text/markdown; charset=UTF-8')
            ->set('Link', '<' . $canonical . '>; rel="canonical"');
        // Crawlers that come back for an unchanged page get a 304, not the page.
        Conditional::send($response, $markdown);
    }

    /**
     * The page's canonical URL and Markdown, cached until its stored tags,
     * its content (nested blocks included) or the element change. What the
     * page shows from other elements (a related entry's title) can lag by
     * up to CACHE_SECONDS.
     *
     * @return array{0: string, 1: string}
     */
    private function cached(Element $element): array
    {
        $stored = (new Query())
            ->select(['hash', 'contentHash', 'rulesVersion'])
            ->from(SeoTable::DOCUMENTS)
            ->where(['elementId' => $element->id, 'siteId' => $element->siteId])
            ->one();
        // Nothing stored (a page resolved without storing): not cached.
        $stored = is_array($stored) ? $stored : null;
        $key = $stored !== null ? self::cacheKey($element, $stored) : null;
        $cache = Craft::$app->getCache();
        $cached = $key !== null ? $cache->get($key) : false;
        if (is_array($cached) && count($cached) === 2 && $cached[1] instanceof MarkdownPage) {
            return [(string)$cached[0], $cached[1]->toMarkdown()];
        }
        $document = Plugin::getInstance()->getDocuments()->document($element);
        $canonical = $document?->canonical ?? (string)ElementUrls::of($element);
        $page = $this->page($element, $document);
        if ($key !== null) {
            $cache->set($key, [$canonical, $page], self::CACHE_SECONDS);
        }

        return [$canonical, $page->toMarkdown()];
    }

    /**
     * Many pages' Markdown versions, from the same cache as their `.md`
     * addresses where it holds them (llms-full.txt reuses what crawlers
     * already asked for), in one query for the lot.
     *
     * @param list<Element> $elements
     * @param array<string, SeoDocument|null> $documents stored documents by "elementId:siteId"
     * @return array<string, MarkdownPage> by "elementId:siteId"
     */
    public function pages(array $elements, array $documents): array
    {
        if ($elements === []) {
            return [];
        }
        $stored = [];
        $rows = (new Query())
            ->select(['elementId', 'siteId', 'hash', 'contentHash', 'rulesVersion'])
            ->from(SeoTable::DOCUMENTS)
            ->where(['elementId' => array_map(static fn(Element $e): int => (int)$e->id, $elements)])
            ->andWhere(['siteId' => array_values(array_unique(array_map(static fn(Element $e): int => (int)$e->siteId, $elements)))])
            ->all();
        foreach ($rows as $row) {
            $stored["{$row['elementId']}:{$row['siteId']}"] = ['hash' => $row['hash'], 'contentHash' => $row['contentHash'], 'rulesVersion' => $row['rulesVersion']];
        }

        $cache = Craft::$app->getCache();
        $pages = [];
        foreach ($elements as $element) {
            $id = "{$element->id}:{$element->siteId}";
            $row = $stored[$id] ?? null;
            $key = $row !== null ? self::cacheKey($element, $row) : null;
            $cached = $key !== null ? $cache->get($key) : false;
            if (is_array($cached) && count($cached) === 2 && $cached[1] instanceof MarkdownPage) {
                $pages[$id] = $cached[1];
                continue;
            }
            $document = $documents[$id] ?? null;
            $pages[$id] = $this->page($element, $document);
            if ($key !== null) {
                $cache->set($key, [$document?->canonical ?? (string)ElementUrls::of($element), $pages[$id]], self::CACHE_SECONDS);
            }
        }

        return $pages;
    }

    /**
     * What a page's cached Markdown is kept under: changes with its stored
     * tags, its content and the element.
     *
     * @param array<string, mixed> $stored its documents row: hash, contentHash, rulesVersion
     */
    private static function cacheKey(Element $element, array $stored): string
    {
        return 'livehand-seo:markdown:' . md5(serialize([
            $element->id,
            $element->siteId,
            $stored,
            $element->dateUpdated?->getTimestamp(),
            // A field taken out is gone at once, not when the cache ends.
            Plugin::getInstance()->getFullText()->version(),
            Plugin::getInstance()->getVersion(),
        ]));
    }

    /** How long a page's Markdown is kept at most (see cached()). */
    private const CACHE_SECONDS = 3600;

    /**
     * What another plugin knows about the page: a product's price, stock
     * and SKU (Commerce), an event's dates (Calendar).
     *
     * @return array<string, string>
     */
    private function facts(Element $element): array
    {
        $source = PageSources::forElement($element);
        if ($source === null || !Plugin::getInstance()->getFullText()->allows($element, FullText::FACTS)) {
            return [];
        }
        $language = $element->getSite()->language;
        $offer = $source->storeOffer($element);
        if ($offer === null) {
            return $source->facts($element, $language);
        }
        $facts = [
            Craft::t('livehand-seo', 'Price', [], $language) => ($offer->isRange() ? "{$offer->lowPrice}–{$offer->highPrice}" : $offer->lowPrice) . ' ' . $offer->currency,
        ];
        $availability = match ($offer->availability) {
            StoreOffer::IN_STOCK => Craft::t('livehand-seo', 'In stock', [], $language),
            StoreOffer::OUT_OF_STOCK => Craft::t('livehand-seo', 'Out of stock', [], $language),
            StoreOffer::BACK_ORDER => Craft::t('livehand-seo', 'On back order', [], $language),
            default => null,
        };
        if ($availability !== null) {
            $facts[Craft::t('livehand-seo', 'Availability', [], $language)] = $availability;
        }
        if ($offer->sku !== null && $offer->sku !== '') {
            $facts[Craft::t('livehand-seo', 'SKU', [], $language)] = $offer->sku;
        }

        return $facts + $source->facts($element, $language);
    }

    /**
     * The fields chosen for the element's type (see FullText) as Markdown
     * blocks, in the field layout's order.
     * A field that can't be read is left out, never the page.
     *
     * @return list<string>
     */
    private function blocks(Element $element, string $url, int $depth): array
    {
        $layout = $element->getFieldLayout();
        if ($layout === null) {
            return [];
        }
        $fullText = Plugin::getInstance()->getFullText();
        $blocks = [];
        foreach ($layout->getVisibleCustomFields($element) as $field) {
            if ($field instanceof SeoField || !$fullText->allows($element, (string)$field->handle)) {
                continue;
            }
            try {
                $block = trim($this->field($element, $field, $url, $depth));
            } catch (Throwable $e) {
                Craft::warning("Couldn’t write the {$field->handle} field of element {$element->id} as Markdown: " . $e->getMessage(), __METHOD__);
                continue;
            }
            if ($block !== '') {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }

    private function field(Element $owner, FieldInterface $field, string $url, int $depth): string
    {
        if ($field instanceof ContentBlock) {
            return implode("\n\n", $this->blocks(FieldPath::block($owner, $field), $url, $depth));
        }
        $value = $owner->getFieldValue((string)$field->handle);
        $label = '**' . MarkdownText::escape(Names::field($field)) . ':**';

        return match (true) {
            $value instanceof HtmlFieldData => HtmlToMarkdown::convert(RichText::html($owner, $field, $value), $url, 2),
            // Neo's blocks come back at every level, in reading order. instanceof needs no Neo installed.
            $field instanceof Matrix, $field instanceof \benf\neo\Field => $this->nested($this->elementsOf($value), $url, $depth),
            $value instanceof ElementQueryInterface, $value instanceof Collection => $this->related($label, $this->elementsOf($value), $owner->getSite()),
            // Nothing for a link to an entry visitors can't see.
            $value instanceof LinkData => ($link = LivePages::link($value))['url'] !== null
                ? $label . ' ' . MarkdownText::link($link['label'] !== '' ? $link['label'] : $link['url'], MarkdownText::absoluteUrl($link['url'], $url)) : '',
            $value instanceof SingleOptionFieldData => $this->options($label, $field, ($value->value ?? '') !== '' ? [$value] : []),
            $value instanceof MultiOptionsFieldData => $this->options($label, $field, $value),
            $field instanceof Table && is_array($value) => $this->table($label, $field, $value),
            $field instanceof PlainText => MarkdownText::paragraphs((string)$value),
            $value instanceof DateTimeInterface => $label . ' ' . MarkdownText::escape(match (true) {
                $field instanceof TimeField, $field instanceof DateField && !$field->showDate => $this->time($value),
                // With a time zone of its own: the day it is there.
                $field instanceof DateField && $field->showTimeZone => $this->date(new DateTime($value->format('Y-m-d'))),
                default => $this->date($value),
            }),
            $value instanceof Money => $label . ' ' . MarkdownText::escape((string)MoneyHelper::toString($value)),
            is_int($value), is_float($value) => $label . ' ' . $value,
            is_string($value) && trim($value) !== '' => $label . ' ' . MarkdownText::escape(trim((string)preg_replace('/\s+/u', ' ', $value))),
            default => '',
        };
    }

    /** @return list<ElementInterface> */
    private function elementsOf(mixed $value): array
    {
        if ($value instanceof ElementQueryInterface) {
            // Loaded for every page being written at once (llms-full.txt), not one by one.
            $value = method_exists($value, 'eagerly') ? $value->eagerly()->all() : $value->all();
        } elseif ($value instanceof Collection) {
            $value = $value->all();
        }

        return is_array($value) ? array_values(array_filter($value, static fn(mixed $e): bool => $e instanceof ElementInterface)) : [];
    }

    /**
     * Matrix blocks (nested entries) and Neo blocks: each one's fields,
     * under its title when it's an entry whose type has one.
     *
     * @param list<ElementInterface> $entries
     */
    private function nested(array $entries, string $url, int $depth): string
    {
        if ($depth >= self::MAX_DEPTH) {
            return '';
        }
        $parts = [];
        foreach ($entries as $entry) {
            // A type of block with no fields chosen: not its title either.
            if (!$entry instanceof Element || !Plugin::getInstance()->getFullText()->covers($entry)) {
                continue;
            }
            $title = $entry instanceof Entry ? trim((string)$entry->title) : '';
            if ($title !== '' && $entry instanceof Entry && $entry->getType()->hasTitleField) {
                $parts[] = '### ' . MarkdownText::escape($title);
            }
            array_push($parts, ...$this->blocks($entry, $url, $depth + 1));
        }

        return implode("\n\n", $parts);
    }

    /**
     * Related elements: images as images, files and pages as links. People
     * and addresses are left out.
     *
     * @param list<ElementInterface> $elements
     */
    private function related(string $label, array $elements, Site $site): string
    {
        $images = [];
        $links = [];
        foreach ($elements as $element) {
            if ($element instanceof User || $element instanceof Address) {
                continue;
            }
            $url = $element->getUrl();
            $title = trim((string)$element);
            if ($element instanceof Asset) {
                // A file storage can have an address without the domain.
                $url = (string)$url !== '' ? Assets::absoluteUrl((string)$url, $site) : null;
                if ($url === null) {
                    continue;
                }
                if ($element->kind === Asset::KIND_IMAGE) {
                    $images[] = MarkdownText::image((string)($element->alt ?: $element->title), $url);
                } else {
                    $links[] = '- ' . MarkdownText::link($title !== '' ? $title : $element->getFilename(), $url);
                }
                continue;
            }
            if ($title === '' && $url === null) {
                continue;
            }
            $links[] = '- ' . ($url !== null ? MarkdownText::link($title, $url) : MarkdownText::escape($title));
        }

        $parts = $images !== [] ? [implode("\n\n", $images)] : [];
        if ($links !== []) {
            $parts[] = $label . "\n" . implode("\n", $links);
        }

        return implode("\n\n", $parts);
    }

    /** @param iterable<mixed> $options */
    private function options(string $label, FieldInterface $field, iterable $options): string
    {
        $names = array_map(MarkdownText::escape(...), Names::options($field, $options));

        return $names !== [] ? $label . ' ' . implode(', ', $names) : '';
    }

    /** @param array<array-key, mixed> $rows */
    private function table(string $label, Table $field, array $rows): string
    {
        $columns = array_filter($field->columns, 'is_array');
        if ($columns === []) {
            return '';
        }
        $table = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cells = [];
            foreach ($columns as $id => $column) {
                $cell = $row[$id] ?? $row[$column['handle'] ?? ''] ?? null;
                $cells[] = match (true) {
                    $cell instanceof DateTimeInterface => ($column['type'] ?? null) === 'time' ? $this->time($cell) : $this->date($cell),
                    is_bool($cell) => $cell ? '✓' : '',
                    is_scalar($cell) => (string)$cell,
                    default => '',
                };
            }
            // A new table field starts with one empty row.
            if (implode('', $cells) !== '') {
                $table[] = $cells;
            }
        }
        if ($table === []) {
            return '';
        }

        return $label . "\n\n" . MarkdownText::table([array_values(array_map(Names::heading(...), $columns)), ...$table]);
    }

    private function date(DateTimeInterface $date): string
    {
        return (string)Craft::$app->getFormatter()->asDate(Dates::local($date), 'long');
    }

    /** As the page's language writes it, such as "9:30 AM". A time has no date: Craft fills in today's. */
    private function time(DateTimeInterface $time): string
    {
        $locale = Craft::$app->getFormattingLocale();

        return (string)(new IntlDateFormatter($locale->aliasOf ?? $locale->id, IntlDateFormatter::NONE, IntlDateFormatter::SHORT, $time->getTimezone()))->format($time);
    }
}
