<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use LiveHand\Seo\Feature;
use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Exceptions\AssetTransformException;
use CraftCms\Cms\Filesystem\Exceptions\FilesystemException;
use CraftCms\Cms\Shared\Exceptions\NotSupportedException;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Queries\AssetQuery;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Assets as AssetsField;
use CraftCms\Cms\Field\BaseRelationField;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Data\LinkData;
use CraftCms\Cms\Field\Data\MultiOptionsFieldData;
use CraftCms\Cms\Field\LinkTypes\BaseElementLinkType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Table as TableField;
use CraftCms\Cms\Field\Time as TimeField;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Money as MoneyHelper;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Twig\Contracts\SafeHtml;
use CraftCms\Cms\User\Elements\User;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;
use LiveHand\Seo\Cp\Text;
use LiveHand\Seo\Engine\Document\Image;
use LiveHand\Seo\Engine\Resolve\Layers\StructuredDataLayer;
use LiveHand\Seo\Engine\Schema\EntityTypes;
use LiveHand\Seo\Engine\Subject\Author;
use LiveHand\Seo\Engine\Subject\Crumb;
use LiveHand\Seo\Engine\Subject\FoundVideo;
use LiveHand\Seo\Engine\Subject\HasRows;
use LiveHand\Seo\Engine\Subject\HasVideos;
use LiveHand\Seo\Engine\Subject\Localization;
use LiveHand\Seo\Engine\Subject\Overrides;
use LiveHand\Seo\Engine\Subject\Subject;
use LiveHand\Seo\Engine\Subject\SubjectKey;
use LiveHand\Seo\Engine\Video\VideoLinks;
use LiveHand\Seo\Field\SeoField;
use LiveHand\Seo\Plugin;
use Money\Money;
use Stringable;
use Twig\Markup;

final class Page implements Subject, HasRows, HasVideos
{
    private const TOKEN_RELATIONS = 20;
    /** The size social networks ask for */
    private const SOCIAL_CROP = ['width' => 1200, 'height' => 630, 'mode' => 'crop'];
    /** @var array<string,true> What else the output depends on, see Changes. */
    public array $dependencies = [];
    public ?DateTimeImmutable $changedAt = null;
    /** @var \WeakMap<ElementInterface, array<string,list<ElementInterface>>> */
    private \WeakMap $loaded;
    /** @var \WeakMap<Stringable,string> */
    private \WeakMap $html;
    private ?Overrides $overrides = null;
    /** @var ?array{?string} */
    private ?array $url = null;
    /** @var ?list<Asset> */
    private ?array $contentAssets = null;
    /** Elements with code or controls inside, or words for browsers which can't show them. The Markdown version has none of these either. */
    private const NOT_TEXT = '~<(script|style|noscript|template|svg|math|iframe|object|video|audio|canvas|form|button|select|textarea)(?![\w-])[^>]*(?<!/)>.*?</\1\s*>~is';
    private const BLOCK_BOUNDARY = '~</?(?:address|article|aside|blockquote|br|dd|div|dl|dt|figcaption|figure|footer|h[1-6]|header|hr|li|main|nav|ol|p|pre|section|table|td|th|tr|ul)\b[^>]*>~i';
    /** @var list<Localization> */
    public array $alternates = [];

    public function __construct(
        public readonly Entry $entry,
        private readonly bool $factsOnly = false,
        private readonly Lookups $lookups = new Lookups(),
    ) {
        $this->loaded = new \WeakMap();
        $this->html = new \WeakMap();
    }

    public function key(): SubjectKey
    {
        return new SubjectKey('entry', (string)$this->entry->id, (string)$this->entry->siteId);
    }

    /** Asked for by most layers, and Craft works it out again each time. */
    public function url(): ?string
    {
        return ($this->url ??= [Pages::url($this->entry)])[0];
    }

    /** This page with only the values which decide its address and indexing. */
    public function facts(): self
    {
        $facts = new self($this->entry, true, $this->lookups);
        $facts->url = [$this->url()];

        return $facts;
    }

    public function contextKeys(): array
    {
        return ['entryType:'.$this->entry->getType()->uid];
    }

    public function value(string $path): string|int|float|bool|null
    {
        switch ($path) {
            case 'id':
                return $this->entry->id;
            case 'title':
                return $this->entry->title;
            case 'slug':
                return $this->entry->slug;
            case 'uri':
                return $this->entry->uri;
            case 'url':
                return $this->url();
            case 'postDate':
                return $this->plain($this->entry->postDate);
            case 'dateCreated':
                return $this->plain($this->entry->dateCreated);
            case 'dateUpdated':
                return $this->plain($this->entry->dateUpdated);
        }

        return $this->valueAt($this->entry, $path);
    }

    private function valueAt(ElementInterface $owner, string $path): string|int|float|bool|null
    {
        $found = FieldPath::find($owner, $path);

        return $found ? $this->fieldValue(...$found) : self::text(FieldPath::generated($owner, $path));
    }

    /** A field's value, for output which changes with whatever the field points to. */
    public function read(ElementInterface $owner, FieldInterface $field): mixed
    {
        $this->follow($owner, $field);

        return $owner->getFieldValue((string)$field->handle);
    }

    /** One which is hidden, scheduled or in the trash can come back, so what's live now isn't enough. */
    private function follow(ElementInterface $owner, FieldInterface $field): void
    {
        foreach ($this->lookups->references($owner, $field) as $id) {
            $this->dependencies[self::elementKey($id)] = true;
        }
    }

    /**
     * The HTML of a value. The tags, the text and the images of a page all need it, and it can take
     * a query and a template for each entry in it.
     */
    public function html(ElementInterface $owner, FieldInterface $field, Stringable $value): string
    {
        return $this->html[$value] ??= (string)self::ownCopy($owner, $field, $value);
    }

    /**
     * A rich text keeps its HTML once it's asked for. The page itself can use the same one,
     * and show things to people who are logged in.
     */
    private static function ownCopy(ElementInterface $owner, FieldInterface $field, Stringable $value): Stringable
    {
        if (property_exists($field, 'parseEmbeds') && $field->parseEmbeds && method_exists($value, 'getRawContent')) {
            // CKEditor would ask each video site for its player, every time. We only need the address.
            $field = clone $field;
            $field->parseEmbeds = false;
            $copy = $field->normalizeValue($value->getRawContent(), $owner);
            if ($copy instanceof Stringable) {
                return $copy;
            }
        }

        return $value instanceof Markup ? clone $value : $value;
    }

    private function fieldValue(ElementInterface $owner, FieldInterface $field): string|int|float|bool|null
    {
        if ($field instanceof BaseRelationField) {
            $parts = [];
            foreach ($this->elements($owner, $field, $field instanceof AssetsField ? null : self::TOKEN_RELATIONS) as $element) {
                if ($element instanceof Asset) {
                    return self::fileUrl($element, $this->entry->getSite());
                }
                // A user's full name only: a username is a login, never published.
                $name = $element instanceof User ? $element->fullName : $element->title;
                if (is_string($name) && trim($name) !== '') {
                    $parts[] = trim($name);
                }
            }

            return $parts !== [] ? implode(', ', $parts) : null;
        }
        $value = $this->read($owner, $field);
        if ($value instanceof Money) {
            $amount = MoneyHelper::toDecimal($value);

            return $amount === false ? null : $amount;
        }
        if ($value instanceof MultiOptionsFieldData) {
            $names = Text::options($field, $value);

            return $names !== [] ? implode(', ', $names) : null;
        }
        if ($field instanceof TableField) {
            // Each cell is there twice, by the ID and the handle of its column.
            $lines = array_map(static fn (array $row) => implode(' ', array_intersect_key($row, $field->columns)), $this->tableRows($field, $value));
            $lines = array_filter($lines, static fn (string $line) => $line !== '');

            return $lines ? implode("\n", $lines) : null;
        }

        return match (true) {
            $value instanceof Markup, $value instanceof SafeHtml => self::text($this->html($owner, $field, $value)),
            $field instanceof TimeField && $value instanceof DateTimeInterface => self::time($value),
            default => $this->plain($value),
        };
    }

    /**
     * @return list<array<string,string>> The text of the cells which have any, by the ID and the handle of their column
     */
    private function tableRows(TableField $field, mixed $rows): array
    {
        return array_map(function (mixed $row) use ($field) {
            $cells = [];
            foreach (is_array($row) ? $field->columns : [] as $id => $column) {
                $handle = $column['handle'] ?? '';
                $cell = $row[$id] ?? $row[$handle] ?? null;
                $cell = $column['type'] === 'time' && $cell instanceof DateTimeInterface ? self::time($cell) : $this->plain($cell);
                if ($cell !== null && $cell !== '' && !is_bool($cell)) {
                    $cells[$id] = (string)$cell;
                    if ($handle) {
                        $cells[$handle] = (string)$cell;
                    }
                }
            }

            return $cells;
        }, is_array($rows) ? array_values($rows) : []);
    }

    /** A time has no date. Craft fills in today's, so the page would change every day. */
    private static function time(DateTimeInterface $time): string
    {
        return $time->format('H:i');
    }

    private function plain(mixed $value): string|int|float|bool|null
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        // Dates in the form structured data needs (ISO 8601 with offset).
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        if ($value instanceof LinkData) {
            // Not the address of an entry visitors can't see.
            $url = $value->getUrl(false);

            return $url !== '' ? $this->link($url) : null;
        }

        return $value instanceof Stringable ? self::text((string)$value) : null;
    }

    private static function text(string $html): string
    {
        // Block elements and line breaks separate words; strip_tags alone
        // would glue "<p>One.</p><p>Two</p>" into "One.Two", and keep the code of a script.
        $html = preg_replace(self::NOT_TEXT, ' ', $html) ?? $html;
        $text = strip_tags((string)preg_replace(self::BLOCK_BOUNDARY, ' $0', $html));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string)preg_replace('/\s+/u', ' ', $text));
    }

    public function rows(string $field, array $columns): array
    {
        [$owner, $layoutField] = FieldPath::find($this->entry, $field) ?? [null, null];
        if ($owner === null) {
            return [];
        }
        $rows = [];
        if ($layoutField instanceof TableField) {
            $value = $this->read($owner, $layoutField);
            $rows = $this->tableRows($layoutField, is_array($value) ? array_slice($value, 0, EntityTypes::MAX_LIST_ITEMS) : []);

            return array_values(array_filter(array_map(static fn (array $row) => array_intersect_key($row, array_flip($columns)), $rows)));
        }
        if (!$layoutField instanceof Matrix) {
            return [];
        }
        foreach (array_slice($this->elements($owner, $layoutField), 0, EntityTypes::MAX_LIST_ITEMS) as $block) {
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

    /**
     * The live elements in a relation or Matrix field. The tags, images, videos and
     * text of a page all use the same ones, so they're loaded once, together with
     * those of the other pages in the batch. A limit is only for large relations.
     *
     * @return list<ElementInterface>
     */
    public function elements(ElementInterface $owner, FieldInterface $field, ?int $limit = null): array
    {
        $handle = (string)$field->handle;
        $loaded = $this->loaded[$owner] ?? [];
        if (isset($loaded[$handle])) {
            return array_slice($loaded[$handle], 0, $limit);
        }
        $key = $limit === null ? $handle : "$handle:$limit";
        if (isset($loaded[$key])) {
            return $loaded[$key];
        }
        $this->follow($owner, $field);
        $alias = "livehandSeo:$handle";
        // Another page of this batch can have loaded them for all its pages.
        $value = $limit === null && $owner->hasEagerLoadedElements($alias)
            ? $owner->getEagerLoadedElements($alias) : $owner->getFieldValue($handle);
        if ($value instanceof ElementQueryInterface) {
            // Queries keep their state, and a template can use this one as well.
            $query = clone $value;
            if ($query instanceof AssetQuery && count($owner->elementQueryResult ?? []) > 1) {
                $query->withTransforms = [self::SOCIAL_CROP];
            }
            $value = $limit === null ? $query->eagerly($alias)->all() : $query->limit($limit)->all();
        } elseif ($value instanceof Collection) {
            $value = $value->all();
        }
        $elements = [];
        foreach (is_array($value) ? $value : [] as $element) {
            if (!$element instanceof ElementInterface) {
                continue;
            }
            if ($field instanceof Matrix) {
                // Unsaved changes in a preview include disabled blocks.
                if ($element->enabled) {
                    $elements[] = $element;
                }
                continue;
            }
            $elements[] = $element;
            $this->dependencies[self::elementKey(self::pageId($element))] = true;
        }
        $this->loaded[$owner] = [$key => $elements] + $loaded;

        return $limit === null ? $elements : array_slice($elements, 0, $limit);
    }

    /** Craft announces a change to a nested entry as a change to its page. */
    private static function pageId(ElementInterface $element): int
    {
        if ($element instanceof NestedElementInterface && $element->getOwnerId()) {
            return (int)FailSafe::run(static fn () => $element->getRootOwner()->id, $element->id);
        }

        return (int)$element->id;
    }

    private static function fileVideo(Asset $asset, Site $site): ?FoundVideo
    {
        $url = self::fileUrl($asset, $site);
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

    public function authors(): array
    {
        $authors = [];
        foreach ($this->entry->getAuthors() as $user) {
            // A name added later must refresh the page too. Never substitute a login.
            $this->dependencies[self::elementKey((int)$user->id)] = true;
            $name = trim((string)$user->fullName);
            if ($name !== '') {
                $authors[] = new Author($name);
            }
        }

        return $authors;
    }

    public function breadcrumbs(): array
    {
        $uri = $this->entry->uri;
        $url = $this->url();
        $site = $this->entry->getSite();
        $home = $site->getBaseUrl();
        if ($uri === null || $uri === '' || $uri === '__home__' || $url === null || $home === null) {
            return [];
        }

        $crumbs = [new Crumb($site->getName(), $home)];
        $segments = explode('/', $uri);
        $siteId = (int)$this->entry->siteId;
        for ($i = 1, $n = count($segments); $i < $n; $i++) {
            $parentUri = implode('/', array_slice($segments, 0, $i));
            // A page created at this address later joins the trail.
            $this->dependencies[self::uriKey($siteId, $parentUri)] = true;
            $parent = $this->lookups->parent($siteId, $parentUri);
            if ($parent === null) {
                // A page without an entry counts if somebody has listed it.
                $listed = $this->lookups->sitePages($siteId)->listed($parentUri);
                if ($listed) {
                    $crumbs[] = new Crumb((string)$listed->label(), TemplatePages::url($site, $listed->uri));
                }
                continue;
            }
            // Renaming, moving, disabling or deleting it changes the trail.
            $this->dependencies[self::elementKey($parent['id'])] = true;
            if ($parent['url'] !== null && $parent['title'] !== '') {
                $crumbs[] = new Crumb($parent['title'], $parent['url']);
            }
        }
        $crumbs[] = new Crumb(trim((string)$this->entry->title) ?: (string)$this->entry->slug, $url);

        return $crumbs;
    }

    public function published(): ?DateTimeImmutable
    {
        $date = $this->entry->postDate;

        return $date !== null ? DateTimeImmutable::createFromInterface($date) : null;
    }

    public function overrides(): Overrides
    {
        return $this->overrides ??= $this->findOverrides();
    }

    private function findOverrides(): Overrides
    {
        $values = FieldPath::overrides($this->entry) ?? new Overrides();

        return $this->factsOnly
            ? new Overrides(canonical: $values->canonical, noindex: $values->noindex, nofollow: $values->nofollow) : $values;
    }

    public static function elementKey(int $id): string
    {
        return "element:$id";
    }

    /** Hashed, because an address can be longer than the column. Craft ignores its capitals. */
    public static function uriKey(int $siteId, string $uri): string
    {
        return "uri:$siteId:".hash('xxh128', mb_strtolower($uri));
    }

    /** With the domain, which the address of a disk can leave out. */
    public static function fileUrl(Asset $asset, Site $site): ?string
    {
        $url = (string)$asset->getUrl();

        return $url !== '' ? Url::absoluteUrl($url, (string)$site->getBaseUrl()) : null;
    }

    /** Where something typed by hand leads on this page. It can leave out the domain as well. */
    public function link(string $url): string
    {
        return Url::absoluteUrl($url, (string)$this->url());
    }

    private static function asset(int|string $ref, Site $site): ?Asset
    {
        $query = Asset::find()->site('*')->unique()->preferSites([$site->id]);

        return (is_numeric($ref) ? $query->id((int)$ref) : $query->uid($ref))->one();
    }

    public static function assetImage(int|string|Asset $ref, Site $site, bool $social = false): ?Image
    {
        $asset = $ref instanceof Asset ? $ref : self::asset($ref, $site);
        if (!$asset || $asset->kind !== 'image' || !($url = self::fileUrl($asset, $site))) {
            return null;
        }

        if ($social) {
            // The stored document needs the final image URL on its first read.
            try {
                $crop = app(AssetTransformers::class)->withImmediateTransforms(
                    fn () => $asset->transform(self::SOCIAL_CROP),
                );
            } catch (NotSupportedException) {
                return null;
            } catch (AssetTransformException|FilesystemException $e) {
                report($e);
                return null;
            }
            return $crop->url ? new Image(Url::absoluteUrl($crop->url, (string)$site->getBaseUrl()),
                self::SOCIAL_CROP['width'], self::SOCIAL_CROP['height'], $asset->alt ?: null) : null;
        }

        return new Image($url, $asset->getWidth(), $asset->getHeight(), $asset->alt ?: null);
    }

    public function image(string $ref): ?Image
    {
        $site = $this->entry->getSite();
        if (str_starts_with($ref, Defaults::IMAGE_REF_FIELD)) {
            foreach ($this->assets($this->entry, 0, substr($ref, strlen(Defaults::IMAGE_REF_FIELD))) as $asset) {
                if ($image = self::assetImage($asset, $site, true)) {
                    return $image;
                }
            }
            return null;
        }
        $default = str_starts_with($ref, Defaults::IMAGE_REF_ASSET);
        if ($default) {
            $ref = substr($ref, strlen(Defaults::IMAGE_REF_ASSET));
        } elseif (!ctype_digit($ref)) {
            return null;
        }
        // Keep the edge while an entry's asset is in the trash so a restore
        // refreshes the page. Defaults refresh through settings.
        if (!$default) {
            $this->dependencies[self::elementKey((int)$ref)] = true;
        }

        return $this->lookups->socialImage($ref, $site);
    }

    /** @param ?string $path The only field to look in */
    private function assets(ElementInterface $owner, int $depth, ?string $path = null): iterable
    {
        [$handle, $rest] = explode('.', (string)$path, 2) + [1 => null];
        foreach ($owner->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if ($path !== null && $field->handle !== $handle) {
                continue;
            }
            if ($field instanceof ContentBlock) {
                yield from $this->assets(FieldPath::block($owner, $field), $depth, $rest);
            }
            foreach ($field instanceof AssetsField || $field instanceof Matrix ? $this->elements($owner, $field) : [] as $item) {
                if ($item instanceof Asset) {
                    yield $item;
                } elseif ($item instanceof Entry && $depth < 3) {
                    yield from $this->assets($item, $depth + 1);
                }
            }
        }
    }

    /** @return list<Asset> */
    private function contentAssets(): array
    {
        return $this->contentAssets ??= iterator_to_array($this->assets($this->entry, 0), false);
    }

    public function contentImages(): array
    {
        if ($this->images === null) {
            $this->images = [];
            foreach ($this->contentAssets() as $asset) {
                if ($image = self::assetImage($asset, $this->entry->getSite())) {
                    $this->images[$asset->id] = $image;
                }
            }
            $this->videos();
            $this->images += $this->inlineImages;
        }

        return array_values($this->images);
    }

    /**
     * The images without alt text, by file name, and the volumes among them which have no field for it.
     *
     * @return array{missing: list<string>, noAltField: list<string>}
     */
    public function altGaps(): array
    {
        $this->contentImages();
        $missing = $volumes = [];
        foreach ($this->images ?? [] as $key => $image) {
            if (trim((string)$image->alt) === '') {
                $missing[$key] = rawurldecode(basename((string)parse_url($image->url, PHP_URL_PATH))) ?: $image->url;
            }
        }
        foreach ($this->contentAssets() as $asset) {
            if (isset($missing[$asset->id]) && !$asset->getFieldLayout()?->isFieldIncluded('alt')) {
                $volumes[(int)$asset->volumeId] = (string)$asset->getVolume()->name;
            }
        }

        return ['missing' => array_values($missing), 'noAltField' => array_values($volumes)];
    }

    /** @var ?array<int|string,Image> By the ID of the file, or by the address of one in a text */
    private ?array $images = null;
    /** @var array<string, FoundVideo>|null */
    private ?array $foundVideos = null;
    /** @var array<string,Image> */
    private array $inlineImages = [];

    /** The value of an attribute of one HTML tag. */
    private static function attribute(string $tag, string $name): string
    {
        preg_match('~\s'.$name.'\s*=\s*(?|"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~i', $tag, $match);

        return trim(html_entity_decode($match[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function inlineMedia(ElementInterface $owner, int $depth = 0): void
    {
        foreach ($owner->getFieldLayout()?->getVisibleCustomFields($owner) ?? [] as $field) {
            if ($field instanceof SeoField || $field instanceof BaseRelationField) {
                continue;
            }
            if ($field instanceof ContentBlock) {
                $this->inlineMedia(FieldPath::block($owner, $field), $depth);
                continue;
            }
            if ($field instanceof Matrix) {
                foreach ($depth < 3 ? $this->elements($owner, $field) : [] as $block) {
                    if ($block instanceof Entry) {
                        $this->inlineMedia($block, $depth + 1);
                    }
                }
                continue;
            }
            $value = $owner->getFieldValue($field->handle);
            if ($value instanceof LinkData) {
                // Only a link typed by hand can be one to a video.
                $value = $value->getLinkType() instanceof BaseElementLinkType ? null : $value->getUrl();
            }
            if (!is_string($value) && !$value instanceof Stringable) {
                continue;
            }
            $html = is_string($value) ? $value : $this->html($owner, $field, $value);
            if (str_contains($html, '<img')) {
                // Not for every text: a page needn't follow all the entries it links to.
                $this->follow($owner, $field);
                preg_match_all('~<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*+>~i', $html, $tags);
                foreach ($tags[0] as $tag) {
                    $src = self::attribute($tag, 'src');
                    $url = $src !== '' ? $this->link(Html::encodeSpaces($src)) : '';
                    if (preg_match('~^https?://~i', $url)) {
                        $alt = self::attribute($tag, 'alt');
                        // The same image can be there twice, and only once with a text.
                        $this->inlineImages[$url] = $alt === '' ? new Image($url) : $this->inlineImages[$url] ?? new Image($url, alt: $alt);
                    }
                }
            }
            if (!Feature::FoundVideos->enabled() || !Plugin::settings()->foundVideos) {
                continue;
            }
            foreach (VideoLinks::inHtml($html) as $link) {
                if (count($this->foundVideos ?? []) >= StructuredDataLayer::MAX_FOUND_VIDEOS) {
                    break;
                }
                $key = $link->key();
                if (!isset($this->dependencies['video:'.$key])) {
                    $this->dependencies['video:'.$key] = true;
                    $video = $this->lookups->video($link);
                    if ($video) {
                        $this->foundVideos[$key] = $video;
                    }
                }
            }
        }
    }

    public function videos(): array
    {
        if ($this->foundVideos !== null) {
            return array_values($this->foundVideos);
        }
        $this->foundVideos = [];
        $this->inlineMedia($this->entry);
        if (Feature::FoundVideos->enabled() && Plugin::settings()->foundVideos) {
            foreach ($this->contentAssets() as $asset) {
                if ($asset->kind === 'video' && ($video = self::fileVideo($asset, $this->entry->getSite()))) {
                    $this->foundVideos[$asset->id] = $video;
                }
            }
        }

        return array_values($this->foundVideos);
    }

    public function localizations(): array
    {
        return $this->alternates;
    }

    public function lastModified(): ?DateTimeImmutable
    {
        return $this->changedAt ?? ($this->entry->dateUpdated ? DateTimeImmutable::createFromInterface($this->entry->dateUpdated) : null);
    }

    public function isLive(): bool
    {
        return Pages::isPublic($this->entry);
    }
}
