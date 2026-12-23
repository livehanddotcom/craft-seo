<?php

namespace livehand\seo\subjects;

use Craft;
use craft\base\Element;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\User;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\elements\db\AssetQuery;
use craft\elements\db\ElementQueryInterface;
use craft\fields\data\LinkData;
use craft\fields\Date as DateField;
use craft\fields\Matrix;
use craft\fields\Time as TimeField;
use craft\htmlfield\HtmlFieldData;
use Illuminate\Support\Collection;
use Throwable;
use craft\fields\Assets as AssetsField;
use craft\fields\BaseRelationField;
use craft\fields\data\MultiOptionsFieldData;
use craft\fields\Table as TableField;
use craft\helpers\MoneyHelper;
use livehand\seo\helpers\Assets;
use livehand\seo\helpers\Dates;
use livehand\seo\helpers\FieldPath;
use livehand\seo\helpers\LivePages;
use livehand\seo\helpers\Names;
use livehand\seo\helpers\RichText;
use Money\Money;
use DateTimeImmutable;
use DateTimeInterface;
use livehand\seo\helpers\ElementUrls;
use livehand\seo\services\Defaults;
use livehand\seo\services\Dependencies;
use livehand\seo\helpers\XDefault;
use livehand\seo\Plugin;
use livehand\seo\engine\Document\Image;
use livehand\seo\engine\Markdown\MarkdownText;
use livehand\seo\engine\Sitemap\SitemapPolicy;
use livehand\seo\engine\Schema\EntityTypes;
use livehand\seo\engine\Schema\StoreOffer;
use livehand\seo\engine\Subject\Author;
use livehand\seo\engine\Subject\Crumb;
use livehand\seo\engine\Subject\FoundVideo;
use livehand\seo\engine\Subject\HasStoreOffer;
use livehand\seo\engine\Subject\HasRows;
use livehand\seo\engine\Subject\HasVideos;
use livehand\seo\engine\Subject\Localization;
use livehand\seo\engine\Subject\Overrides;
use livehand\seo\engine\Subject\Subject;
use livehand\seo\engine\Subject\SubjectKey;
use livehand\seo\engine\Resolve\Layers\StructuredDataLayer;
use livehand\seo\engine\Video\VideoLink;
use livehand\seo\engine\Video\VideoLinks;
use livehand\seo\sources\PageSources;
use Stringable;

/**
 * Exposes a Craft element to the core through the Subject interface.
 *
 * This class is the security boundary for content: value() returns only
 * plain content values, never objects with behaviour, and never renders
 * Twig. (Craft does, for an entry inside a rich text: see RichText.)
 *
 * What it reads can depend on who reads it, so everything here has to run
 * as a visitor of the page's site: see Visitor and Documents::resolve().
 */
final class ElementSubject implements Subject, HasStoreOffer, HasVideos, HasRows
{
    /** Opening/closing tags of block elements, plus <br> and <hr>. */
    private const BLOCK_BOUNDARY = '~</?(?:address|article|aside|blockquote|br|dd|div|dl|dt|figcaption|figure|footer|h[1-6]|header|hr|li|main|nav|ol|p|pre|section|table|td|th|tr|ul)\b[^>]*>~i';

    /** @var array<string, true> dependency keys recorded while resolving; see Dependencies */
    private array $dependencies = [];

    private readonly Lookups $lookups;

    /** @var list<FoundVideo>|null see videos() */
    private ?array $videos = null;

    /** How deep videos are looked for in Matrix and Neo blocks. */
    private const VIDEO_DEPTH = 3;

    /** @var list<Image>|null */
    private ?array $contentImages = null;
    /** File names of content images without alt text (see altGaps()). */
    private array $altMissing = [];
    /** Volumes whose images have nowhere to enter alt text, by name. */
    private array $altNoField = [];
    /** @var array<int, bool> whether each volume's layout has the alt field */
    private static array $volumeHasAlt = [];

    /**
     * @param bool $indexabilityOnly only what decides whether this version
     *     is indexable (robots, canonical): no other language versions, images,
     *     breadcrumbs or authors. Used for a page's translations, so resolving
     *     a page never recurses through them and stays cheap.
     * @param DateTimeImmutable|null $contentChangedAt when the page's content last
     *     changed (see Documents::resolveAndStore()); without it, its last save
     */
    public function __construct(
        private readonly Element $element,
        private readonly bool $indexabilityOnly = false,
        ?Lookups $lookups = null,
        private readonly ?DateTimeImmutable $contentChangedAt = null,
    ) {
        $this->lookups = $lookups ?? Plugin::getInstance()->getDocuments()->getLookups();
    }

    /**
     * Other elements and addresses this subject's document was built from,
     * as Dependencies keys. Complete once the document is resolved.
     *
     * @return list<string>
     */
    public function dependencies(): array
    {
        return array_keys($this->dependencies);
    }

    public function key(): SubjectKey
    {
        return new SubjectKey(
            type: $this->element::refHandle() ?? 'element',
            id: (string)$this->element->id,
            siteId: (string)$this->element->siteId,
        );
    }

    public function url(): ?string
    {
        return ElementUrls::of($this->element);
    }

    public function contextKeys(): array
    {
        $keys = ['elementType:' . $this->element::class];

        if ($this->element instanceof Entry) {
            $section = $this->element->getSection(); // null for nested entries (Matrix)
            if ($section !== null) {
                $keys[] = 'section:' . $section->uid;
            }
            $keys[] = 'entryType:' . $this->element->getType()->uid;
        } elseif ($this->element instanceof Category) {
            $keys[] = 'categoryGroup:' . $this->element->getGroup()->uid;
        } elseif (($group = PageSources::groupOf($this->element)) !== null) {
            $keys[] = $group->source->kind() . ':' . $group->uid;
        }

        return $keys;
    }

    /**
     * YouTube, Vimeo, Wistia and Loom videos (embeds, links, URLs) and video
     * files in the page's fields, Matrix and Neo blocks included, each once.
     * Linked videos come from what's stored (see services\Videos): ones not
     * asked about yet are left out until their details arrive. Each video is
     * recorded as a dependency, so its details arriving, or the file
     * changing, refreshes the page.
     */
    public function videos(): array
    {
        if ($this->videos !== null) {
            return $this->videos;
        }
        $this->videos = [];
        if ($this->indexabilityOnly || !Plugin::getInstance()->getVideos()->isEnabled()) {
            return $this->videos;
        }

        $found = [];
        try {
            $this->collectVideos($this->element, 0, $found);
        } catch (Throwable $e) {
            Craft::warning("Couldn’t look for videos in element {$this->element->id}: {$e->getMessage()}", __METHOD__);
        }
        $service = Plugin::getInstance()->getVideos();
        foreach ($found as $key => $item) {
            if ($item instanceof VideoLink) {
                $this->dependencies[Dependencies::videoKey($key)] = true;
                $video = $service->video($item);
            } else {
                $this->dependencies[Dependencies::elementKey((int)$item->id)] = true;
                $video = $this->fileVideo($item);
            }
            if ($video !== null) {
                $this->videos[] = $video;
            }
        }

        return $this->videos;
    }

    /**
     * Videos in an element's fields, in reading order, by key; nested blocks
     * up to VIDEO_DEPTH. Stops at StructuredDataLayer::MAX_FOUND_VIDEOS.
     *
     * @param array<string, VideoLink|Asset> $found
     */
    private function collectVideos(ElementInterface $element, int $depth, array &$found): void
    {
        foreach (FieldPath::visible($element) as [$owner, $field]) {
            if (count($found) >= StructuredDataLayer::MAX_FOUND_VIDEOS) {
                return;
            }
            $this->collectFieldVideos($owner, $field, $depth, $found);
        }
    }

    /** @param array<string, VideoLink|Asset> $found */
    private function collectFieldVideos(ElementInterface $owner, FieldInterface $field, int $depth, array &$found): void
    {
        $value = $owner->getFieldValue((string)$field->handle);
        $links = match (true) {
            $value instanceof HtmlFieldData => VideoLinks::inHtml(RichText::html($owner, $field, $value)),
            // Only a link typed by hand can be one to a video, not one to an entry.
            $value instanceof LinkData => $value->getElementQuery() === null ? array_filter([VideoLinks::fromUrl($value->getUrl())]) : [],
            is_string($value) => VideoLinks::inHtml($value),
            default => null,
        };
        if ($links !== null) {
            foreach ($links as $link) {
                $found[$link->key()] ??= $link;
            }

            return;
        }
        if ($field instanceof AssetsField && ($value instanceof AssetQuery || $value instanceof Collection)) {
            $assets = $value instanceof AssetQuery ? (clone $value)->kind(Asset::KIND_VIDEO)->limit(StructuredDataLayer::MAX_FOUND_VIDEOS)->all() : $value->all();
            foreach ($assets as $asset) {
                if ($asset instanceof Asset && $asset->kind === Asset::KIND_VIDEO) {
                    $found['asset:' . $asset->id] ??= $asset;
                }
            }

            return;
        }
        // Matrix blocks (nested entries) and Neo blocks. instanceof needs no Neo installed.
        if (($field instanceof Matrix || $field instanceof \benf\neo\Field) && $depth < self::VIDEO_DEPTH) {
            $blocks = $value instanceof ElementQueryInterface ? $value->all() : ($value instanceof Collection ? $value->all() : []);
            foreach ($blocks as $block) {
                if ($block instanceof ElementInterface) {
                    $this->collectVideos($block, $depth + 1, $found);
                }
            }
        }
    }

    /**
     * The images in the page's content, for its sitemap entry: image assets
     * in its fields (Matrix and Neo blocks included) and images in rich
     * text, in reading order, each once, up to SitemapPolicy::MAX_IMAGES.
     * Each asset is a dependency, so replacing or moving it refreshes the page.
     *
     * @return list<Image>
     */
    public function contentImages(): array
    {
        if ($this->contentImages !== null) {
            return $this->contentImages;
        }
        $found = [];
        if (!$this->indexabilityOnly) {
            try {
                $this->collectImages($this->element, 0, $found);
            } catch (Throwable $e) {
                Craft::warning("Couldn’t look for images in element {$this->element->id}: {$e->getMessage()}", __METHOD__);
            }
        }
        $this->contentImages = [];
        foreach ($found as $item) {
            if ($item instanceof Asset) {
                $this->dependencies[Dependencies::elementKey((int)$item->id)] = true;
                $url = $this->fileUrl($item);
                if ($url !== null) {
                    $alt = is_string($item->alt) && trim($item->alt) !== '' ? $item->alt : null;
                    $this->contentImages[] = new Image($url, $item->getWidth() ?: null, $item->getHeight() ?: null, $alt);
                    if ($alt === null) {
                        $this->altMissing[] = (string)$item->filename;
                        if (!self::volumeHasAlt($item)) {
                            $this->altNoField[] = (string)($item->getVolume()->name ?? '');
                        }
                    }
                }
            } else {
                $this->contentImages[] = new Image($item);
            }
        }

        return $this->contentImages;
    }

    /**
     * The page's content images without alt text, for the SEO checks: their
     * file names, and the volumes among them with no Alternative Text field.
     *
     * @return array{missing: list<string>, noAltField: list<string>}
     */
    public function altGaps(): array
    {
        $this->contentImages();

        return ['missing' => array_values(array_unique($this->altMissing)), 'noAltField' => array_values(array_unique(array_filter($this->altNoField)))];
    }

    private static function volumeHasAlt(Asset $asset): bool
    {
        $volumeId = (int)$asset->volumeId;

        return self::$volumeHasAlt[$volumeId] ??= (bool)$asset->getFieldLayout()?->isFieldIncluded('alt');
    }

    /** @param array<string, Asset|string> $found image assets by "asset:{id}", image URLs by URL */
    private function collectImages(ElementInterface $element, int $depth, array &$found): void
    {
        foreach (FieldPath::visible($element) as [$owner, $field]) {
            if (count($found) >= SitemapPolicy::MAX_IMAGES) {
                return;
            }
            $value = $owner->getFieldValue((string)$field->handle);
            if ($field instanceof AssetsField && ($value instanceof AssetQuery || $value instanceof Collection)) {
                $assets = $value instanceof AssetQuery ? (clone $value)->kind(Asset::KIND_IMAGE)->limit(SitemapPolicy::MAX_IMAGES)->all() : $value->all();
                foreach ($assets as $asset) {
                    if ($asset instanceof Asset && $asset->kind === Asset::KIND_IMAGE) {
                        $found['asset:' . $asset->id] ??= $asset;
                    }
                }
            } elseif ($value instanceof HtmlFieldData || (is_string($value) && str_contains($value, '<img'))) {
                preg_match_all('~<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*+>~i', $value instanceof HtmlFieldData ? RichText::html($owner, $field, $value) : $value, $tags);
                foreach ($tags[0] as $tag) {
                    $src = self::attribute($tag, 'src');
                    if ($src === '') {
                        continue;
                    }
                    // alt="" counts too: Craft's HTML cleanup adds it to every
                    // image that has none, so there it can't mean "decorative".
                    if (self::attribute($tag, 'alt') === '') {
                        $this->altMissing[] = rawurldecode(basename((string)parse_url($src, PHP_URL_PATH)));
                    }
                    $url = $this->link(str_replace(' ', '%20', $src));
                    if (preg_match('~^https?://~i', $url)) {
                        $found[$url] ??= $url;
                    }
                }
            } elseif (($field instanceof Matrix || $field instanceof \benf\neo\Field) && $depth < self::VIDEO_DEPTH) {
                $blocks = $value instanceof ElementQueryInterface ? $value->all() : ($value instanceof Collection ? $value->all() : []);
                foreach ($blocks as $block) {
                    if ($block instanceof ElementInterface) {
                        $this->collectImages($block, $depth + 1, $found);
                    }
                }
            }
        }
    }

    /** The value of an attribute of one HTML tag, or '' if it has none. */
    private static function attribute(string $tag, string $name): string
    {
        preg_match('~\s' . $name . '\s*=\s*(?|"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~i', $tag, $match);

        return trim(html_entity_decode($match[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** Where something typed by hand leads on this page. It can leave out the domain. */
    private function link(string $url): string
    {
        return MarkdownText::absoluteUrl($url, (string)$this->url());
    }

    /** The address of a file with the domain, which a filesystem can leave out ("/uploads"). */
    private function fileUrl(Asset $asset): ?string
    {
        $url = (string)$asset->getUrl();

        return $url !== '' ? Assets::absoluteUrl($url, $this->element->getSite()) : null;
    }

    /** A video file as structured data: its title, alt text, file and date; the thumbnail is the page's. */
    private function fileVideo(Asset $asset): ?FoundVideo
    {
        $url = $this->fileUrl($asset);
        if ($url === null) {
            return null;
        }
        $created = $asset->dateCreated;

        return new FoundVideo(
            key: 'asset:' . $asset->id,
            name: trim((string)$asset->title) !== '' ? trim((string)$asset->title) : (string)$asset->filename,
            description: is_string($asset->alt) && trim($asset->alt) !== '' ? trim($asset->alt) : null,
            uploadDate: $created !== null ? DateTimeImmutable::createFromInterface($created) : null,
            contentUrl: $url,
            encodingFormat: $asset->getMimeType(),
        );
    }

    /** A Commerce product's price and stock; null for everything else. */
    public function storeOffer(): ?StoreOffer
    {
        return PageSources::forElement($this->element)?->storeOffer($this->element);
    }

    public function value(string $path): string|int|float|bool|Stringable|null
    {
        switch ($path) {
            case 'id':
                return $this->element->id;
            case 'title':
                return $this->element->title;
            case 'slug':
                return $this->element->slug;
            case 'uri':
                return $this->element->uri;
            case 'url':
                return ElementUrls::of($this->element);
            case 'postDate':
                return self::plain($this->postDate());
            case 'dateCreated':
                return self::plain($this->element->dateCreated);
            case 'dateUpdated':
                return self::plain($this->element->dateUpdated);
        }

        // Another plugin's own attributes (a Calendar event's start and end).
        $sourceValue = str_contains($path, '.') ? null : PageSources::forElement($this->element)?->value($this->element, $path);
        if ($sourceValue !== null) {
            return $sourceValue;
        }

        return $this->valueAt($this->element, $path);
    }

    /** A dotted path names a field in a Content Block ("hero.heading"), nothing else ("author.name"). */
    private function valueAt(ElementInterface $owner, string $path): string|int|float|bool|null
    {
        $found = FieldPath::find($owner, $path);

        return $found !== null ? $this->fieldValue(...$found) : null;
    }

    /**
     * A Matrix or Neo field's enabled blocks, or a table's rows, as plain
     * text by column: a block's sub-field handles (and "title"), a table's
     * column handles. Sub-fields give what their tokens give (an asset's
     * URL, related titles).
     */
    public function rows(string $field, array $columns): array
    {
        [$owner, $layoutField] = FieldPath::find($this->element, $field) ?? [null, null];
        if ($owner === null || $layoutField === null) {
            return [];
        }
        $value = $owner->getFieldValue((string)$layoutField->handle);
        $rows = [];
        if ($layoutField instanceof TableField) {
            $tableRows = self::tableRows($layoutField, is_array($value) ? array_slice($value, 0, EntityTypes::MAX_LIST_ITEMS) : []);

            return array_values(array_filter(array_map(static fn(array $row): array => array_intersect_key($row, array_flip($columns)), $tableRows)));
        }
        if (!$layoutField instanceof Matrix && !$layoutField instanceof \benf\neo\Field) {
            return [];
        }
        $blocks = match (true) {
            $value instanceof ElementQueryInterface => (clone $value)->status(Element::STATUS_ENABLED)->limit(EntityTypes::MAX_LIST_ITEMS)->all(),
            $value instanceof Collection => $value->take(EntityTypes::MAX_LIST_ITEMS)->all(),
            default => [],
        };
        foreach ($blocks as $block) {
            if (!$block instanceof Element || ($block->enabled === false)) {
                continue;
            }
            $row = [];
            foreach ($columns as $column) {
                $cell = $column === 'title' ? $block->title : $this->valueAt($block, $column);
                if ($cell !== null && $cell !== '' && !is_bool($cell)) {
                    $row[$column] = trim((string)$cell);
                }
            }
            $row = array_filter($row, static fn (string $cell): bool => $cell !== '');
            if ($row !== []) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** Related elements read for a token, at most: their titles, or an asset's URL. */
    private const TOKEN_RELATIONS = 20;

    /**
     * A field's value for a token. Besides plain values: an Assets field
     * gives its first file's absolute URL; Entries, Categories, Tags and
     * Users fields their titles (or names), separated by commas; a Money
     * field its amount; Checkboxes and Multi-select their chosen labels;
     * a Table one row per line, cells separated by spaces; a Link field its
     * address, unless visitors can't see what it leads to. Related elements
     * become dependencies, so the page follows their changes.
     */
    private function fieldValue(ElementInterface $owner, FieldInterface $field): string|int|float|bool|null
    {
        $value = $owner->getFieldValue((string)$field->handle);
        if ($field instanceof BaseRelationField) {
            $related = match (true) {
                $value instanceof ElementQueryInterface => (clone $value)->limit($field instanceof AssetsField ? 1 : self::TOKEN_RELATIONS)->all(),
                $value instanceof Collection => $value->take(self::TOKEN_RELATIONS)->all(),
                default => [],
            };
            $parts = [];
            foreach ($related as $element) {
                if (!$element instanceof ElementInterface) {
                    continue;
                }
                $this->dependencies[Dependencies::elementKey((int)$element->id)] = true;
                if ($element instanceof Asset) {
                    return $this->fileUrl($element);
                }
                // A user's full name only: a username is a login, never published.
                $name = $element instanceof User ? $element->fullName : $element->title;
                if (is_string($name) && trim($name) !== '') {
                    $parts[] = trim($name);
                }
            }

            return $parts !== [] ? implode(', ', $parts) : null;
        }
        if ($value instanceof Money) {
            $amount = MoneyHelper::toDecimal($value);

            return $amount === false ? null : $amount;
        }
        if ($value instanceof MultiOptionsFieldData) {
            $names = Names::options($field, $value);

            return $names !== [] ? implode(', ', $names) : null;
        }
        if ($field instanceof TableField && is_array($value)) {
            // Each cell is there twice, by the ID and the handle of its column: one copy is enough.
            $lines = array_map(static fn(array $row): string => implode(' ', array_intersect_key($row, $field->columns)), self::tableRows($field, $value));
            $lines = array_filter($lines, static fn(string $line): bool => $line !== '');

            return $lines !== [] ? implode("\n", $lines) : null;
        }
        if ($value instanceof LinkData) {
            $link = LivePages::link($value);
            if ($link['elementId'] !== null) {
                // Also one which is hidden: it can come back.
                $this->dependencies[Dependencies::elementKey($link['elementId'])] = true;
            }

            return $link['url'] !== null ? $this->link($link['url']) : null;
        }

        return match (true) {
            $value instanceof HtmlFieldData => self::text(RichText::html($owner, $field, $value)),
            $value instanceof DateTimeInterface => match (true) {
                $field instanceof TimeField, $field instanceof DateField && !$field->showDate => self::time($value),
                // With a time zone of its own.
                $field instanceof DateField && $field->showTimeZone => $value->format(DateTimeInterface::ATOM),
                default => self::plain($value),
            },
            default => self::plain($value),
        };
    }

    /**
     * A table's rows as plain text: the cells which have any, by both the ID
     * and the handle of their column.
     *
     * @param array<array-key, mixed> $rows
     * @return list<array<string, string>>
     */
    private static function tableRows(TableField $field, array $rows): array
    {
        return array_map(static function(mixed $row) use ($field): array {
            $cells = [];
            foreach (is_array($row) ? $field->columns : [] as $id => $column) {
                $handle = $column['handle'] ?? '';
                $cell = $row[$id] ?? $row[$handle] ?? null;
                $cell = ($column['type'] ?? null) === 'time' && $cell instanceof DateTimeInterface ? self::time($cell) : self::plain($cell);
                if ($cell !== null && $cell !== '' && !is_bool($cell)) {
                    $cells[$id] = (string)$cell;
                    if ($handle !== '') {
                        $cells[$handle] = (string)$cell;
                    }
                }
            }

            return $cells;
        }, array_values($rows));
    }

    /** A time has no date. Craft fills in today's, so the page would change every day. */
    private static function time(DateTimeInterface $time): string
    {
        return $time->format('H:i');
    }

    public function overrides(): Overrides
    {
        // Asked for by several layers, and by the sitemap row: found once.
        return $this->overrides ??= FieldPath::overrides($this->element) ?? new Overrides();
    }

    private ?Overrides $overrides = null;

    /**
     * References: an asset ID (the SEO field), "asset:{uid}" (a default
     * image) or "field:{path}" (the first asset in one of the element's
     * assets fields; a default image field).
     */
    public function image(string $ref): ?Image
    {
        if ($this->indexabilityOnly) {
            return null;
        }
        if ($ref === Defaults::IMAGE_REF_SOURCE) {
            return PageSources::forElement($this->element)?->image($this->element);
        }
        $asset = match (true) {
            ctype_digit($ref) => $this->dependentAsset((int)$ref),
            str_starts_with($ref, Defaults::IMAGE_REF_ASSET) => $this->dependentAsset(substr($ref, strlen(Defaults::IMAGE_REF_ASSET))),
            str_starts_with($ref, Defaults::IMAGE_REF_FIELD) => $this->fieldAsset(substr($ref, strlen(Defaults::IMAGE_REF_FIELD))),
            default => null,
        };
        if ($asset === null) {
            return null;
        }

        return AssetImages::image($asset, $this->element->getSite(), $this->lookups);
    }

    /**
     * An asset by ID (the page's own SEO field image: replacing, editing or
     * deleting it refreshes this page) or UID (a default image: shared by
     * many pages, so changing it refreshes them by their defaults instead;
     * see Defaults::handleAssetChanged()).
     */
    private function dependentAsset(int|string $ref): ?Asset
    {
        $asset = AssetImages::find($ref, (int)$this->element->siteId, $this->lookups);
        if (is_int($ref)) {
            $this->dependencies[Dependencies::elementKey($ref)] = true;
        }

        return $asset;
    }

    /**
     * The first image in one of the element's assets fields. Changing the
     * field saves the element, which refreshes the page anyway; the asset is
     * recorded too, so editing or replacing it does.
     */
    private function fieldAsset(string $path): ?Asset
    {
        [$owner, $field] = FieldPath::find($this->element, $path) ?? [null, null];
        if ($owner === null || !$field instanceof AssetsField) {
            return null;
        }
        $value = $owner->getFieldValue((string)$field->handle);
        $asset = match (true) {
            $value instanceof AssetQuery => (clone $value)->kind('image')->one(),
            is_iterable($value) => self::firstImage($value),
            default => null,
        };
        if (!$asset instanceof Asset) {
            return null;
        }
        $this->dependencies[Dependencies::elementKey((int)$asset->id)] = true;

        return $asset;
    }

    /** @param iterable<mixed> $assets eager-loaded field value */
    private static function firstImage(iterable $assets): ?Asset
    {
        foreach ($assets as $asset) {
            if ($asset instanceof Asset && $asset->kind === Asset::KIND_IMAGE) {
                return $asset;
            }
        }

        return null;
    }

    /**
     * The element's other enabled language versions in the same site group.
     * Sites in other groups are separate sites (another brand or market),
     * not translations, even when a section propagates to them. Each says
     * whether it's indexable, so hreflang skips noindex versions.
     */
    public function localizations(): array
    {
        if ($this->indexabilityOnly) {
            return [];
        }

        $localizations = [];
        $groupId = $this->element->getSite()->groupId;
        $documents = Plugin::getInstance()->getDocuments();

        foreach ($this->element->getLocalized()->all() as $localized) {
            // getLocalized() can include the element's own site; the interface excludes it.
            // A job also gets the versions in sites which are turned off.
            if (!$localized instanceof Element
                || $localized->siteId === $this->element->siteId
                || $localized->getSite()->groupId !== $groupId
                || !$localized->getSite()->getEnabled()
            ) {
                continue;
            }
            $url = ElementUrls::of($localized);
            if ($url === null) {
                continue;
            }
            $site = $localized->getSite();
            $localizations[] = new Localization(
                siteId: (string)$localized->siteId,
                language: $site->language,
                url: $url,
                isXDefault: XDefault::isXDefault($site),
                indexable: $documents->isIndexable($localized),
            );
        }
        // In site ID order, however they were loaded (a refresh window or
        // Craft's own query): the same page always comes out the same,
        // and reordering sites changes nothing.
        usort($localizations, static fn(Localization $a, Localization $b): int => (int)$a->siteId <=> (int)$b->siteId);

        return $localizations;
    }

    public function lastModified(): ?DateTimeImmutable
    {
        return Dates::system($this->contentChangedAt ?? $this->element->dateUpdated);
    }

    public function published(): ?DateTimeImmutable
    {
        return Dates::system($this->postDate());
    }

    /** Entries and some page sources' elements (Commerce products) have a post date; other elements, their creation date. */
    private function postDate(): ?DateTimeInterface
    {
        if ($this->element instanceof Entry) {
            return $this->element->postDate;
        }

        return PageSources::forElement($this->element)?->postDate($this->element) ?? $this->element->dateCreated;
    }

    /**
     * The entry's authors, by full name. Authors without a full name are
     * left out: the alternative is their username, which is a login name
     * and must never be published.
     */
    public function authors(): array
    {
        if ($this->indexabilityOnly || !$this->element instanceof Entry) {
            return [];
        }

        $authors = [];
        foreach ($this->element->getAuthors() as $user) {
            $name = $user instanceof User ? trim((string)$user->fullName) : '';
            if ($name !== '') {
                $authors[] = new Author($name);
                // A new name on the user's account updates the page.
                $this->dependencies[Dependencies::elementKey((int)$user->id)] = true;
            }
        }

        return $authors;
    }

    /**
     * Home › each page found at a parent of this page's URI › this page.
     * Following the URI (not the structure) also covers channel entries
     * under an index page, like blog/hello-world under blog. Path segments
     * with no page at them are skipped.
     *
     * Records each parent address and page as a dependency, so renaming,
     * moving, adding or removing a parent page refreshes this one.
     */
    public function breadcrumbs(): array
    {
        if ($this->indexabilityOnly) {
            return [];
        }
        $uri = $this->element->uri;
        $url = ElementUrls::of($this->element);
        $site = $this->element->getSite();
        $home = $site->getBaseUrl();
        if ($uri === null || $uri === '' || $uri === Element::HOMEPAGE_URI || $url === null || $home === null) {
            return [];
        }

        $crumbs = [new Crumb($site->getName(), $home)];
        $segments = explode('/', $uri);
        $siteId = (int)$this->element->siteId;
        for ($i = 1, $n = count($segments); $i < $n; $i++) {
            $parentUri = implode('/', array_slice($segments, 0, $i));
            // A page created at this address later joins the trail.
            $this->dependencies[Dependencies::uriKey($siteId, $parentUri)] = true;
            $parent = $this->lookups->remember("parent:{$siteId}:{$parentUri}", static function() use ($parentUri, $siteId): ?array {
                $element = LivePages::at($parentUri, $siteId);

                return $element !== null && $element->id !== null
                    ? ['id' => (int)$element->id, 'url' => $element->getUrl(), 'title' => trim((string)$element->title)]
                    : null;
            });
            if ($parent === null) {
                continue;
            }
            // Renaming, moving, disabling or deleting it changes the trail.
            $this->dependencies[Dependencies::elementKey($parent['id'])] = true;
            if ($parent['url'] !== null && $parent['title'] !== '') {
                $crumbs[] = new Crumb($parent['title'], $parent['url']);
            }
        }
        $crumbs[] = new Crumb(trim((string)$this->element->title) ?: (string)$this->element->slug, $url);

        return $crumbs;
    }

    public function isLive(): bool
    {
        return in_array($this->element->getStatus(), [Entry::STATUS_LIVE, Element::STATUS_ENABLED], true);
    }

    /**
     * Reduces a field value to plain content. Rich text becomes plain text;
     * relations, arrays and other objects are not exposed (yet).
     */
    private static function plain(mixed $value): string|int|float|bool|null
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        // Dates in the form structured data needs (ISO 8601 with offset).
        if ($value instanceof DateTimeInterface) {
            return Dates::system($value)->format(DateTimeInterface::ATOM);
        }

        return $value instanceof Stringable ? self::text((string)$value) : null;
    }

    private static function text(string $html): string
    {
        // Block elements and line breaks separate words; strip_tags alone
        // would glue "<p>One.</p><p>Two</p>" into "One.Two".
        $text = strip_tags((string)preg_replace(self::BLOCK_BOUNDARY, ' $0', $html));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string)preg_replace('/\s+/u', ' ', $text));
    }
}
