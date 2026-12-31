<?php

namespace livehand\seo\services;

use Closure;
use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\db\Query;
use craft\elements\db\EagerLoadPlan;
use craft\db\Table as CraftTable;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\Json;
use craft\helpers\Queue;
use craft\web\Request;
use craft\helpers\UrlHelper;
use DateTime;
use DateTimeImmutable;
use Throwable;
use livehand\seo\db\Table;
use livehand\seo\helpers\ElementUrls;
use livehand\seo\helpers\FailSafe;
use livehand\seo\helpers\Inserts;
use livehand\seo\helpers\FindingText;
use livehand\seo\helpers\SiteContexts;
use livehand\seo\helpers\StaticCaches;
use livehand\seo\helpers\TagsBefore;
use livehand\seo\helpers\Visitor;
use livehand\seo\jobs\ResolveDocuments;
use livehand\seo\jobs\RefreshDocuments;
use livehand\seo\engine\Checks\Finding;
use livehand\seo\Plugin;
use livehand\seo\subjects\AssetImages;
use livehand\seo\subjects\ElementSubject;
use livehand\seo\subjects\Lookups;
use livehand\seo\subjects\PageRules;
use livehand\seo\subjects\PageSubject;
use livehand\seo\subjects\SitePages;
use livehand\seo\subjects\TemplatePage;
use livehand\seo\sources\PageGroup;
use livehand\seo\sources\PageSources;
use craft\elements\Category;
use craft\elements\Entry;
use craft\models\CategoryGroup;
use craft\models\EntryType;
use craft\models\Site;
use livehand\seo\engine\Document\MainHeading;
use livehand\seo\engine\Document\PageOverrides;
use livehand\seo\engine\Document\Image;
use livehand\seo\engine\Document\Robots;
use livehand\seo\engine\Document\SeoDocument;
use livehand\seo\engine\Document\TemplateTags;
use livehand\seo\engine\Render\HeadRenderer;
use livehand\seo\engine\Render\HtmlHeadRenderer;
use livehand\seo\engine\Resolve\Layer;
use livehand\seo\engine\Resolve\LayeredResolver;
use livehand\seo\engine\Resolve\Layers\OverridesLayer;
use livehand\seo\engine\Resolve\Layers\RobotsRulesLayer;
use livehand\seo\engine\Resolve\Layers\SubjectLayer;
use livehand\seo\engine\Resolve\Layers\TemplateLayer;
use livehand\seo\engine\Resolve\Layers\StructuredDataLayer;
use livehand\seo\engine\Schema\JsonLdError;
use livehand\seo\engine\Site\SiteContext;
use livehand\seo\engine\Schema\JsonLdTemplate;
use livehand\seo\engine\Schema\PageType;
use livehand\seo\engine\Schema\SchemaIssue;
use livehand\seo\engine\Schema\EntityTemplate;
use livehand\seo\engine\Schema\SchemaSettings;
use livehand\seo\engine\Schema\SchemaValidator;
use livehand\seo\Feature;
use livehand\seo\engine\Resolve\DocumentField;
use livehand\seo\engine\Resolve\Resolution;
use livehand\seo\engine\Resolve\Resolver;
use livehand\seo\engine\Resolve\TraceEntry;
use livehand\seo\engine\Subject\Crumb;
use livehand\seo\engine\Template\SafeTokenEngine;
use livehand\seo\engine\Support\Urls;
use livehand\seo\engine\Template\TemplateSyntaxError;
use yii\base\Application;
use yii\base\Component;
use yii\queue\cli\Queue as CliQueue;

/**
 * The precompute pipeline:
 *
 *   element saved → enqueue() → one ResolveDocuments job per request
 *     → resolveAndStoreMany() (also stores each page's sitemap row, see Sitemaps)
 *   page view → headHtml() → one indexed lookup → stored document,
 *     rendered (a few hundredths of a millisecond)
 *
 * If no stored document exists yet, headHtml() resolves inline once and
 * stores the result, so a page is never served without SEO output.
 */
class Documents extends Component
{
    /**
     * @event PagesChangedEvent Pages whose stored SEO output changed, once it's
     * written. Static caches holding them are out of date (see StaticCaches,
     * which also tells Blitz).
     */
    public const EVENT_AFTER_CHANGE_PAGES = 'afterChangePages';

    /** The plugin setting that asks for large pictures in search results. */
    public const LAYER_LARGE_PREVIEWS = 'Large image previews';
    public const LAYER_SITE_DEFAULTS = 'Site defaults';

    /** Dropped when anything a page without an element shows may have changed; see pageHeadHtml(). */
    public const PAGE_HEAD_TAG = 'livehand-seo:page-head';

    /**
     * Bump whenever a change alters the output for pages: tags, JSON-LD,
     * sitemap rows, findings. Every stored page is then re-resolved in the
     * background, after the update. A plugin update that doesn't bump it
     * re-resolves nothing, so most updates cost no background work.
     *
     * The test suite fails when the output changes and this wasn't bumped.
     */
    public const RULES_REVISION = 22;

    /** Pages queued (see push()) before they're written to Craft's queue, mid-request. */
    private const FLUSH_EVERY = 1000;

    /** Holds the rules version last checked, so a change either way (update or rollback) triggers a check. */
    private const RULES_CHECK_CACHE_KEY = 'livehand-seo:rules-checked';

    /** Replaces the built-in resolver for every element when set (tests, other plugins). */
    private ?Resolver $resolver = null;
    private ?HeadRenderer $renderer = null;
    private ?SafeTokenEngine $tokenEngine = null;

    /** @var array<string, Resolver> built-in resolvers, per site and entry type, for this request */
    private array $resolvers = [];

    /** Set when the template outputs {{ seo.head }}, so auto-injection doesn't duplicate tags. */
    private bool $headRendered = false;

    /** What the request's templates set with seo.set() and friends (see SeoVariable). */
    private ?PageOverrides $overrides = null;

    /** @var array<string, bool> element:site => whether that version is indexable, for this request */
    private array $indexable = [];

    /** @var array<string, callable> run before pages are queued (see beforeFlush()) */
    private array $beforeFlush = [];

    /** @var array{0: string, 1: SeoDocument|null}|null the viewed page's stored document (see storedForView()) */
    private ?array $viewed = null;

    /** @var array<string, list<string>> eagerLoadPaths() by element type, for one job */
    private array $eagerLoadPaths = [];

    /** @var array<int, SiteContext> per site, for this request */
    private array $siteContexts = [];

    /** @var array<int, PageRules> per site, for this request */
    private array $pageRules = [];

    /** See pageHeadTags(). */
    private ?TagsBefore $pageHeadTags = null;

    /** @var array<string, array{siteName: string, visited: array<string, string>, heads: array<int, array{title: string|null, html: string}>}> what pageHeadHtml() has cached for this page */
    private array $pageHeads = [];

    /** @var array{path: string, siteName: string, pages: SitePages}|null see newPage() */
    private ?array $newPage = null;

    /** What {{ seo.head }} gave the template. */
    private ?string $printedHead = null;

    private ?Lookups $lookups = null;

    /**
     * element:site pairs queued and not yet started, so one save (which
     * fires once per site while propagating) queues each pair once. A pair
     * leaves when its job starts: a long-running queue worker must queue it
     * again for later changes.
     *
     * @var array<string, true>
     */
    private array $queued = [];

    /**
     * Pairs this request queued that aren't in a job yet. They go into
     * jobs together (see flushQueued()) at the end of the request, or
     * before the queue runs its next job in this process.
     *
     * @var array<string, array{int, int}>
     */
    private array $pending = [];

    /** @var array<int, true> IDs of elements saved without a URL (see queueWithoutUrl()) */
    private array $withoutUrl = [];

    private bool $flushRegistered = false;

    /** Pages per ResolveDocuments job: a bulk resave makes several jobs, each a few seconds at most. */
    private const PAGES_PER_JOB = 100;

    public function setResolver(Resolver $resolver): void
    {
        $this->resolver = $resolver;
    }

    /**
     * The resolver for one element. Defaults differ per site and entry type
     * (or category group, or product type), so the built-in resolver is assembled per
     * combination and reused for the rest of the request (bulk resaves
     * resolve many entries of a type).
     */
    public function getResolver(Element $element): Resolver
    {
        if ($this->resolver !== null) {
            return $this->resolver;
        }

        $type = self::typeOf($element);
        $key = $element->siteId . ':' . ($type->uid ?? '-');

        return $this->resolvers[$key] ??= new LayeredResolver($this->layers($element, $type));
    }

    /**
     * Works out a page's tags the way a logged-out visitor of its site gets
     * them, whoever they're worked out by: see Visitor.
     */
    private function resolve(Element $element, ?ElementSubject $subject = null): Resolution
    {
        return Visitor::of($element->getSite(), fn(): Resolution => $this->getResolver($element)
            ->resolve($subject ?? new ElementSubject($element), $this->siteContext($element->getSite())));
    }

    /**
     * As resolve(), with the defaults as they are now and never stored, for
     * the control panel. It can leave out the page's SEO field.
     */
    private function resolveNow(Element $element, bool $withOverrides = true, ?ElementSubject $subject = null): Resolution
    {
        $site = $element->getSite();
        // The layers' names are for whoever is looking.
        $resolver = new LayeredResolver($this->layers($element, self::typeOf($element), $withOverrides));

        return Visitor::of($site, static fn(): Resolution => $resolver
            ->resolve($subject ?? new ElementSubject($element), SiteContexts::fromSite($site)));
    }

    /** The site as the resolver sees it (its name for titles, base URL), built once per site. */
    private function siteContext(Site $site): SiteContext
    {
        return $this->siteContexts[(int)$site->id] ??= SiteContexts::fromSite($site);
    }

    /** What an element gets defaults from on top of its site's: its entry type, category group or page source group (a Commerce product type, …). */
    private static function typeOf(Element $element): EntryType|CategoryGroup|PageGroup|null
    {
        return match (true) {
            $element instanceof Entry => $element->getType(),
            $element instanceof Category => $element->getGroup(),
            default => PageSources::groupOf($element),
        };
    }

    /**
     * Drops the per-request caches (resolvers, indexable versions), e.g.
     * after defaults change. Jobs call this first: a long-running queue
     * worker would otherwise keep using what it built for earlier jobs.
     */
    public function forgetResolvers(): void
    {
        $this->resolvers = [];
        $this->eagerLoadPaths = [];
        $this->viewed = null;
        $this->indexable = [];
        $this->siteContexts = [];
        $this->pageRules = [];
        $this->pageHeadTags = null;
        $this->lookups?->forget();
        Plugin::getInstance()->getIdentity()->forget();
        Plugin::getInstance()->getVideos()->forget();
    }

    /**
     * The resolver for pages with no element: the site's defaults and
     * structured data. A listed one also has values of its own.
     */
    private function getPageResolver(Site $site, bool $isListed): Resolver
    {
        return $this->resolver ?? ($this->resolvers["page:{$site->id}:" . (int)$isListed]
            ??= new LayeredResolver($this->pageLayers($this->pageRules($site), $isListed)));
    }

    /** @return list<Layer> */
    private function pageLayers(PageRules $rules, bool $isListed, bool $withOverrides = true): array
    {
        $layers = [new SubjectLayer(), ...self::settingsLayers()];
        $this->addTemplateLayer($layers, self::LAYER_SITE_DEFAULTS, $rules->defaults);
        if ($isListed) {
            if ($withOverrides) {
                $layers[] = new OverridesLayer();
            }
            // As for an entry: these win, and they decide what's in the sitemap.
            $robotsRules = Plugin::getInstance()->getCrawl()->robotsHeaderRules();
            if ($robotsRules->rules !== []) {
                $layers[] = new RobotsRulesLayer($robotsRules);
            }
        }
        if ($this->structuredDataEnabled()) {
            $layers[] = new StructuredDataLayer(new SchemaSettings($rules->identity, PageType::WebPage, null));
        }

        return $layers;
    }

    /** What the pages of a site with no element share, looked up once per site. */
    private function pageRules(Site $site): PageRules
    {
        if (isset($this->pageRules[(int)$site->id])) {
            return $this->pageRules[(int)$site->id];
        }
        $plugin = Plugin::getInstance();
        $defaults = $plugin->getDefaults()->effectiveSiteDefaults($site);
        $uid = $defaults['ogImage'] ?? null;
        $asset = is_string($uid) ? AssetImages::find($uid, (int)$site->id, $this->getLookups()) : null;

        return $this->pageRules[(int)$site->id] = new PageRules(
            context: $this->siteContext($site),
            defaults: $defaults,
            identity: $this->structuredDataEnabled() ? $plugin->getIdentity()->forSite($site) : null,
            image: $asset !== null ? AssetImages::image($asset, $site, $this->getLookups()) : null,
            pages: $plugin->getTemplatePages()->ofSite((int)$site->id),
        );
    }

    /**
     * The same for a page view, from the cache: this takes a few queries and
     * Craft's whole project config, which most page views never load. For an
     * hour at most, as the tags made with it are cached for a day.
     */
    private function cachedPageRules(Site $site, string $key): PageRules
    {
        // What's made with these is kept, too.
        $this->pageHeadTags();
        if (!isset($this->pageRules[(int)$site->id])) {
            $cache = Craft::$app->getCache();
            $rules = $cache->get("livehand-seo:page-rules:{$key}");
            if (!$rules instanceof PageRules) {
                $tags = TagsBefore::of([self::PAGE_HEAD_TAG, TemplatePages::CACHE_TAG]);
                $rules = $this->pageRules($site);
                $cache->set("livehand-seo:page-rules:{$key}", $rules, 3600, $tags);
            }
            $this->pageRules[(int)$site->id] = $rules;
        }

        return $this->pageRules[(int)$site->id];
    }

    /**
     * What the tags kept for page views depend on, from before this request
     * read anything to make them.
     */
    private function pageHeadTags(): TagsBefore
    {
        return $this->pageHeadTags ??= TagsBefore::of([self::PAGE_HEAD_TAG]);
    }

    /** Has the next visit to a page of the current site count as its first one today (see newPage()). */
    public function forgetVisits(string $path): void
    {
        $key = $this->pageRulesKey(Craft::$app->getSites()->getCurrentSite());
        Craft::$app->getCache()->delete(self::pageHeadKey($key, 1, $path));
    }

    /** Changes with everything that what's kept for the page views of a site is made from, besides what its tags are for. */
    private function pageRulesKey(Site $site): string
    {
        return md5(Json::encode([
            $site->id,
            $site->getName(),
            $site->getBaseUrl(),
            $this->rulesVersion(),
            Plugin::getInstance()->getVersion(),
            $this->forcesNoindex(),
            // The plugin's project config isn't hashed in on every request:
            // a change to it drops these (see Plugin, PAGE_HEAD_TAG). Craft
            // stores it a moment later, with a new version: a view in between
            // still has the old config, and must not keep it for the new one.
            Craft::$app->getInfo()->configVersion,
            Plugin::getInstance()->getSettings()->toArray(),
            Plugin::getInstance()->edition,
        ]));
    }

    private static function pageHeadKey(string $rulesKey, int $pageNum, string $path): string
    {
        return 'livehand-seo:page-head:' . md5("{$rulesKey}:{$pageNum}:{$path}");
    }

    /**
     * What the plugin settings say about every page. Below all defaults:
     * those, the SEO field and robots header rules can say otherwise.
     *
     * @return list<Layer>
     */
    private static function settingsLayers(): array
    {
        return Plugin::getInstance()->getSettings()->largeImagePreviews
            ? [new TemplateLayer(self::LAYER_LARGE_PREVIEWS, [], new Robots(maxImagePreview: 'large'))]
            : [];
    }

    /** Lookups pages share while resolving (default images, parent pages); forgotten with the resolvers. */
    public function getLookups(): Lookups
    {
        return $this->lookups ??= new Lookups();
    }

    /**
     * What to eager-load when resolving many elements of a type at once:
     * the other language versions (hreflang) and the assets fields any
     * defaults take images from. Craft loads these for a whole batch in a
     * few queries instead of a few per page.
     *
     * @param class-string<ElementInterface> $elementType
     * @param bool $localized false when the batch already holds every
     *     language version of its elements: see shareLocalized()
     * @return list<string>
     */
    public function eagerLoadPaths(string $elementType, bool $localized = true): array
    {
        return $this->eagerLoadPaths[$elementType . ($localized ? ':localized' : '')] ??= $this->buildEagerLoadPaths($elementType, $localized);
    }

    /**
     * @param class-string<ElementInterface> $elementType
     * @return list<string>
     */
    private function buildEagerLoadPaths(string $elementType, bool $localized): array
    {
        $defaults = Plugin::getInstance()->getDefaults();
        $configs = array_map(static fn(Site $site): array => $defaults->getSiteDefaults($site->uid), Craft::$app->getSites()->getAllSites(true));
        if ($elementType === Entry::class) {
            foreach (Craft::$app->getEntries()->getAllEntryTypes() as $entryType) {
                $configs[] = $defaults->getEntryTypeDefaults($entryType->uid);
            }
        } elseif ($elementType === Category::class) {
            foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
                $configs[] = $defaults->getCategoryGroupDefaults($group->uid);
            }
        }

        // What sites set differently for their types: image fields, tokens.
        foreach ($defaults->allSiteOverrides() as $kinds) {
            foreach ($kinds as $types) {
                array_push($configs, ...array_values($types));
            }
        }

        $paths = $localized ? ['localized'] : [];
        $layouts = [];
        if ($elementType === Entry::class) {
            // Article authors (structured data), else one query per page.
            $paths[] = 'authors';
            $layouts = array_map(static fn(EntryType $type) => $type->getFieldLayout(), Craft::$app->getEntries()->getAllEntryTypes());
        } elseif ($elementType === Category::class) {
            $layouts = array_map(static fn(CategoryGroup $group) => $group->getFieldLayout(), Craft::$app->getCategories()->getAllGroups());
        }
        array_push($paths, ...$this->fieldEagerLoadPaths($layouts, $configs));
        $source = PageSources::forElementType($elementType);
        if ($source !== null) {
            // E.g. Commerce variants: their prices and stock (structured data).
            array_push($paths, ...$source->refreshPaths());
            foreach ($source->groups() as $group) {
                $configs[] = $defaults->getGroupDefaults($source, $group->uid);
            }
        }
        foreach ($configs as $config) {
            $handle = $config['ogImageField'] ?? null;
            if (is_string($handle) && preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/', $handle)) {
                $paths[] = $handle;
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Fields a page's resolution reads elements from: those its sitemap
     * images and videos are found in (assets, Matrix and Neo fields), and
     * relation fields the defaults' templates name ({entry.related}).
     * Eager-loaded, they cost a query per field for the whole batch.
     *
     * @param list<\craft\models\FieldLayout> $layouts
     * @param list<array<string, mixed>> $configs
     * @return list<string>
     */
    private function fieldEagerLoadPaths(array $layouts, array $configs): array
    {
        $named = [];
        array_walk_recursive($configs, static function(mixed $value) use (&$named): void {
            if (is_string($value) && preg_match_all('/\b(?:entry|object)\.([a-zA-Z][a-zA-Z0-9_]*)/', $value, $m)) {
                foreach ($m[1] as $handle) {
                    $named[$handle] = true;
                }
            }
        });
        $paths = [];
        foreach ($layouts as $layout) {
            foreach ($layout->getCustomFields() as $field) {
                $handle = (string)$field->handle;
                if ($field instanceof \craft\fields\ContentBlock) {
                    // Craft loads these for all pages at once by itself. Asked
                    // for here, their value would be a collection.
                    continue;
                }
                // Assets, Matrix and Neo fields: read for sitemap images
                // (every listed page) and videos, else one query per block.
                $holdsVideos = self::holdsVideos($field);
                if ($field instanceof \craft\base\EagerLoadingFieldInterface && ($holdsVideos || isset($named[$handle]))) {
                    $paths[$handle] = true;
                }
                if ($holdsVideos) {
                    // Video files and blocks inside blocks, as deep as
                    // ElementSubject looks: else one query per block.
                    foreach (self::nestedVideoPaths($field, $handle, 1) as $path) {
                        $paths[$path] = true;
                    }
                }
            }
        }

        return array_map('strval', array_keys($paths));
    }

    private static function holdsVideos(\craft\base\FieldInterface $field): bool
    {
        return $field instanceof \craft\fields\Assets || $field instanceof \craft\fields\Matrix || $field instanceof \benf\neo\Field;
    }

    /**
     * Eager-load paths for the Assets, Matrix and Neo fields inside a
     * Matrix or Neo field's blocks ("body.images", "body.inner.images"),
     * down to the depth ElementSubject looks for videos.
     *
     * @return list<string>
     */
    private static function nestedVideoPaths(\craft\base\FieldInterface $field, string $prefix, int $depth): array
    {
        if ($depth >= self::VIDEO_DEPTH) {
            return [];
        }
        $layouts = [];
        if ($field instanceof \craft\fields\Matrix) {
            foreach ($field->getEntryTypes() as $entryType) {
                $layouts[] = $entryType->getFieldLayout();
            }
        } elseif ($field instanceof \benf\neo\Field) {
            foreach ($field->getBlockTypes() as $blockType) {
                $layouts[] = $blockType->getFieldLayout();
            }
        }
        $paths = [];
        foreach ($layouts as $layout) {
            foreach ($layout->getCustomFields() as $inner) {
                if (!$inner instanceof \craft\base\EagerLoadingFieldInterface || !self::holdsVideos($inner)) {
                    continue;
                }
                $path = $prefix . '.' . $inner->handle;
                $paths[$path] = true;
                foreach (self::nestedVideoPaths($inner, $path, $depth + 1) as $deeper) {
                    $paths[$deeper] = true;
                }
            }
        }

        return array_map('strval', array_keys($paths));
    }

    /**
     * Whether this version of a page may be an hreflang target: it has a
     * URL, isn't noindex and is canonical to itself. Resolved without its
     * own translations, so it never recurses, and without its texts: another
     * page asks, and a template in them would run for nothing (see
     * Visitor::withPage() for what else it could do).
     */
    public function isIndexable(Element $element): bool
    {
        $key = "{$element->id}:{$element->siteId}";
        if (isset($this->indexable[$key])) {
            return $this->indexable[$key];
        }
        if (!ElementUrls::isPage($element)) {
            return $this->indexable[$key] = false;
        }

        $type = self::typeOf($element);
        $resolver = $this->resolver ?? ($this->resolvers["indexing:{$element->siteId}:" . ($type->uid ?? '-')]
            ??= new LayeredResolver($this->layers($element, $type, indexingOnly: true)));
        $document = $resolver->resolve(
            new ElementSubject($element, indexabilityOnly: true),
            $this->siteContext($element->getSite()),
        )->document;

        return $this->indexable[$key] = self::indexableDocument($document, ElementUrls::of($element));
    }

    /** Whether a resolved document makes its page an hreflang target; see isIndexable(). */
    private static function indexableDocument(SeoDocument $document, ?string $url): bool
    {
        return $url !== null
            && $document->robots->index
            && ($document->canonical === null || Urls::same($document->canonical, $url));
    }

    public function setRenderer(HeadRenderer $renderer): void
    {
        $this->renderer = $renderer;
    }

    public function getRenderer(): HeadRenderer
    {
        return $this->renderer ??= new HtmlHeadRenderer();
    }

    /**
     * Canonical, non-draft elements with a page of their own get a document.
     * Those without a URI (assets, users, nested entries) don't have one,
     * nor do those which are a place on another page.
     */
    public function shouldHaveDocument(ElementInterface $element): bool
    {
        return $element instanceof Element
            && $element->id !== null
            && $element->siteId !== null
            && ElementUrls::isPage($element)
            && !ElementHelper::isDraftOrRevision($element);
    }

    public function enqueue(ElementInterface $element): void
    {
        // Nested entries (Matrix blocks) are part of their owner's page, and
        // their content counts toward its lastmod: refresh the owner too.
        if ($element instanceof NestedElementInterface && !ElementHelper::isDraftOrRevision($element)) {
            $owner = $element->getOwner();
            if ($owner !== null && $owner->id !== $element->id) {
                $this->enqueue($owner);
            }
        }

        if (!$this->shouldHaveDocument($element)) {
            // A saved page that lost its URL (e.g. its section stopped
            // having URLs) keeps nothing: no tags, no sitemap row. Looked
            // up together later: most elements without a URL never had one.
            if ($element instanceof Element && $element->id !== null && $element->siteId !== null
                && !ElementHelper::isDraftOrRevision($element)
            ) {
                $this->withoutUrl[(int)$element->id] = true;
                if (count($this->withoutUrl) >= self::FLUSH_EVERY) {
                    $this->flushQueued();
                }
                $this->registerFlush();
            }

            return;
        }

        $this->push((int)$element->id, (int)$element->siteId);

        // Every language version links to the others (hreflang), so a save
        // in one site (a new slug, disabling a language) refreshes the
        // element in its other sites too. The job skips sites it isn't in.
        foreach (ElementHelper::supportedSitesForElement($element) as $site) {
            $this->push((int)$element->id, (int)$site['siteId']);
        }
    }

    /**
     * Queues one element in one site, without touching its other sites
     * (used when something it depends on changed; see Dependencies).
     */
    public function queueOne(int $elementId, int $siteId): void
    {
        $this->push($elementId, $siteId);
    }

    /**
     * Queues one element in a site and the other sites in its group, whose
     * hreflang links depend on whether this version is indexable.
     */
    public function queueInGroup(int $elementId, Site $site): void
    {
        foreach (Craft::$app->getSites()->getSitesByGroupId((int)$site->groupId, true) as $groupSite) {
            $this->push($elementId, (int)$groupSite->id);
        }
    }

    /**
     * Queues the elements saved without a URL that still have something
     * stored, in every site that has: the version without one is forgotten
     * (see forgetWithoutUrl()), and the others stop linking to it.
     */
    private function queueWithoutUrl(): void
    {
        $elementIds = array_keys($this->withoutUrl);
        $this->withoutUrl = [];
        foreach (array_chunk($elementIds, 500) as $chunk) {
            $rows = (new Query())->select(['elementId', 'siteId'])->from(Table::DOCUMENTS)->where(['elementId' => $chunk])->all();
            foreach ($rows as $row) {
                $key = "{$row['elementId']}:{$row['siteId']}";
                // Not push(): it would flush again from in here.
                if (!isset($this->queued[$key])) {
                    $this->queued[$key] = true;
                    $this->pending[$key] = [(int)$row['elementId'], (int)$row['siteId']];
                }
            }
        }
    }

    /**
     * Queues the page to be resolved again when its source says it next
     * changes on its own (PageSource::nextChange(): a sale starting or
     * ending; or its future post date), as a delayed job. Once per page and time: a page stored again
     * before then doesn't queue another.
     */
    private function scheduleNextChange(Element $element): void
    {
        try {
            $at = PageSources::forElement($element)?->nextChange($element);
            // A future post date: the page goes live then, and its held
            // IndexNow ping (Sitemaps::storeRow()) is sent on that refresh.
            $postDate = $element->postDate ?? null;
            if ($postDate instanceof \DateTimeInterface && $postDate->getTimestamp() > time()
                && ($at === null || $postDate < $at)) {
                $at = $postDate;
            }
            if ($at !== null) {
                Plugin::getInstance()->getSchedule()->refreshAt((int)$element->id, (int)$element->siteId, $at);
            }
        } catch (Throwable $e) {
            Craft::warning("Couldn’t schedule the page’s next refresh: {$e->getMessage()}", __METHOD__);
        }
    }

    /** Called when a job that resolves the pair starts; see $queued. */
    public function markStarted(int $elementId, int $siteId): void
    {
        unset($this->queued["{$elementId}:{$siteId}"]);
    }

    /** Queues one element in one site, unless it's already waiting. */
    private function push(int $elementId, int $siteId): void
    {
        $key = "{$elementId}:{$siteId}";
        if (isset($this->queued[$key])) {
            return;
        }
        $this->queued[$key] = true;
        $this->pending[$key] = [$elementId, $siteId];
        // A resave of many elements (a console resave, a Feed Me import, a
        // Shopify sync) queues as it goes: memory stays flat, and what's
        // done is queued even if the process dies before its end.
        if (count($this->pending) >= self::FLUSH_EVERY) {
            $this->flushQueued();
        }
        $this->registerFlush();
    }

    private function registerFlush(): void
    {
        if (!$this->flushRegistered) {
            $this->flushRegistered = true;
            Craft::$app->on(Application::EVENT_AFTER_REQUEST, fn() => $this->flushQueued());
            // A queue run in this process (a long-running worker, a console
            // command, a job that saves elements) reserves its next job
            // right after this event: the pages must be in the queue by then.
            Craft::$app->getQueue()->on(CliQueue::EVENT_WORKER_LOOP, fn() => $this->flushQueued());
        }
    }

    /**
     * Runs a callback once before this request's pages are queued (at its
     * end, or before a queue worker's next job): for changes collected as
     * they happen and looked up together, like Commerce stock movements.
     */
    public function beforeFlush(string $key, callable $callback): void
    {
        $this->beforeFlush[$key] = $callback;
        $this->registerFlush();
    }

    /**
     * Queues the pages this request changed, in as few jobs as possible
     * (one, unless it saved more than PAGES_PER_JOB pages). One job per
     * page used to cost Craft's queue more than resolving the page.
     */
    public function flushQueued(): void
    {
        $callbacks = $this->beforeFlush;
        $this->beforeFlush = [];
        foreach ($callbacks as $callback) {
            $callback();
        }
        $this->queueWithoutUrl();
        if ($this->pending === []) {
            return;
        }
        $pages = array_values($this->pending);
        $this->pending = [];
        foreach (array_chunk($pages, self::PAGES_PER_JOB) as $chunk) {
            Queue::push(new ResolveDocuments(['pages' => $chunk]));
        }
        // Remembering every queued page would grow without end in a long
        // console run; past this many, a page saved again is queued again.
        if (count($this->queued) > self::FLUSH_EVERY * 10) {
            $this->queued = [];
        }
    }

    /**
     * Gives each element its other language versions from the same batch,
     * as eager-loading "localized" would (versions enabled overall and in
     * their site), when the batch holds every site's version. Eager-loading
     * would load and build all of them again: four of every five elements
     * in a five-language site.
     *
     * @param list<Element> $elements
     */
    public static function shareLocalized(array $elements): void
    {
        $byId = [];
        foreach ($elements as $element) {
            $byId[$element->id][] = $element;
        }
        $plan = new EagerLoadPlan(['handle' => 'localized', 'alias' => 'localized']);
        foreach ($byId as $versions) {
            foreach ($versions as $element) {
                $others = array_values(array_filter(
                    $versions,
                    static fn(Element $other): bool => $other !== $element && $other->enabled && $other->getEnabledForSite() !== false,
                ));
                $element->setEagerLoadedElements('localized', $others, $plan);
            }
        }
    }

    /**
     * Loads pages by element ID and site, whatever their status, together
     * and with what resolving them reads (see eagerLoadPaths()). Pages that
     * no longer exist are left out.
     *
     * @param list<array{int, int}> $pages element ID and site ID
     * @return list<Element>
     */
    public function findPages(array $pages): array
    {
        $idsBySite = [];
        foreach ($pages as [$elementId, $siteId]) {
            $idsBySite[(int)$siteId][] = (int)$elementId;
        }
        $allIds = array_values(array_unique(array_merge(...array_values($idsBySite ?: [[]]))));
        if ($allIds === []) {
            return [];
        }
        /** @var array<int, string> $types */
        $types = (new Query())->select(['id', 'type'])->from(CraftTable::ELEMENTS)->where(['id' => $allIds])->pairs();

        $wanted = [];
        $byType = [];
        foreach ($idsBySite as $siteId => $ids) {
            foreach ($ids as $id) {
                $wanted["$id:$siteId"] = true;
                if (isset($types[$id])) {
                    $byType[$types[$id]][$id] = true;
                }
            }
        }

        // Only some of the pages' sites (one store's scheduled refresh, a
        // per-site dependency): each site's own query, its translations
        // loaded with it (localized) but without their eager loads.
        $siteCount = count(Craft::$app->getSites()->getAllSiteIds(true));
        if ($siteCount > 1 && count($wanted) * 2 <= count($allIds) * $siteCount) {
            return $this->findPagesPerSite($idsBySite, $types);
        }

        $found = [];
        foreach ($byType as $type => $typeIds) {
            if (!is_subclass_of($type, ElementInterface::class)) {
                continue;
            }
            // Every language version at once: each is built once and handed
            // to the others as their translations (shareLocalized), instead
            // of each site's query eager-loading all the others again.
            $query = $type::find()
                ->id(array_keys($typeIds))
                ->siteId('*')
                ->status(null)
                ->drafts(null)
                ->provisionalDrafts(null)
                ->revisions(null)
                ->with($this->eagerLoadPaths($type, localized: false));
            $versions = array_values(array_filter($query->all(), static fn(mixed $element): bool => $element instanceof Element));
            self::shareLocalized($versions);
            foreach ($versions as $element) {
                if (isset($wanted["{$element->id}:{$element->siteId}"])) {
                    $found[] = $element;
                }
            }
        }

        return $found;
    }

    /**
     * @param array<int, list<int>> $idsBySite
     * @param array<int, string> $types element type by ID
     * @return list<Element>
     */
    private function findPagesPerSite(array $idsBySite, array $types): array
    {
        $found = [];
        foreach ($idsBySite as $siteId => $ids) {
            $byType = [];
            foreach (array_unique($ids) as $id) {
                if (isset($types[$id])) {
                    $byType[$types[$id]][] = $id;
                }
            }
            foreach ($byType as $type => $typeIds) {
                if (!is_subclass_of($type, ElementInterface::class)) {
                    continue;
                }
                $query = $type::find()
                    ->id($typeIds)
                    ->siteId($siteId)
                    ->status(null)
                    ->drafts(null)
                    ->provisionalDrafts(null)
                    ->revisions(null)
                    ->with($this->eagerLoadPaths($type));
                foreach ($query->all() as $element) {
                    if ($element instanceof Element) {
                        $found[] = $element;
                    }
                }
            }
        }

        return $found;
    }

    /** How deep in blocks videos are looked for: ElementSubject::VIDEO_DEPTH. */
    private const VIDEO_DEPTH = 3;

    /** Columns resolveAndStore() reads from a stored document. */
    private const STORED_COLUMNS = ['elementId', 'siteId', 'hash', 'contentHash', 'contentChangedAt', 'rulesVersion'];

    /**
     * Resolves many pages and stores what changed. What's stored for them
     * (documents, sitemap rows, findings, dependencies) is read up front, in
     * four queries instead of four per page; a page whose output didn't
     * change then costs no queries at all.
     *
     * @param list<ElementInterface> $elements
     */
    public function resolveAndStoreMany(array $elements, bool $contentMayHaveChanged = true): void
    {
        $unique = $places = [];
        foreach ($elements as $element) {
            if ($element instanceof Element && $this->shouldHaveDocument($element)) {
                // Once each: a page's new rows are inserted once at the end.
                $unique["{$element->id}:{$element->siteId}"] = $element;
            } elseif ($element instanceof Element && !ElementUrls::isPage($element)) {
                $places[(int)$element->id] = true;
            }
        }
        // Versions before 1.0.2 stored these as pages.
        $this->forgetWithoutUrl(array_keys($places));
        $elements = array_values($unique);
        if ($elements === []) {
            return;
        }

        $where = [
            'elementId' => array_values(array_unique(array_map(static fn(Element $e): int => (int)$e->id, $elements))),
            'siteId' => array_values(array_unique(array_map(static fn(Element $e): int => (int)$e->siteId, $elements))),
        ];
        $load = static function(string $table, array $columns) use ($where): array {
            $byPage = [];
            foreach ((new Query())->select($columns)->from($table)->where($where)->all() as $row) {
                $byPage["{$row['elementId']}:{$row['siteId']}"][] = $row;
            }

            return $byPage;
        };
        $documents = $load(Table::DOCUMENTS, self::STORED_COLUMNS);
        $sitemapRows = $load(Table::SITEMAP_ROWS, Sitemaps::STORED_COLUMNS);
        $findings = $load(Table::FINDINGS, Findings::STORED_COLUMNS);
        $dependencies = $load(Table::DEPENDENCIES, ['elementId', 'siteId', 'dependency']);
        // The videos the pages showed last time, in one query rather than one per video.
        $videoKeys = [];
        foreach ($dependencies as $rows) {
            foreach ($rows as $row) {
                if (str_starts_with((string)$row['dependency'], Dependencies::VIDEO_PREFIX)) {
                    $videoKeys[] = substr((string)$row['dependency'], strlen(Dependencies::VIDEO_PREFIX));
                }
            }
        }
        $videos = Plugin::getInstance()->getVideos();
        $videos->preload($videoKeys);
        // The pages' content, where it's hashed: every page when it may have
        // changed, else only pages with no content state stored yet (a
        // first build), which would otherwise be hashed without it.
        $needContent = $contentMayHaveChanged ? $elements : array_values(array_filter(
            $elements,
            static fn(Element $e): bool => empty($documents["{$e->id}:{$e->siteId}"][0]['contentHash'])
                || empty($documents["{$e->id}:{$e->siteId}"][0]['contentChangedAt']),
        ));
        $content = $needContent !== [] ? $this->contentSources($needContent) : [];
        $loaded = array_fill_keys(array_map(static fn(Element $e): string => "{$e->id}:{$e->siteId}", $needContent), true);

        // What integrations read per page (Commerce stock, price
        // schedules), read for the batch at once.
        $bySource = [];
        foreach ($elements as $element) {
            $source = PageSources::forElement($element);
            if ($source !== null) {
                $bySource[$source->handle()] ??= ['source' => $source, 'elements' => []];
                $bySource[$source->handle()]['elements'][] = $element;
            }
        }
        foreach ($bySource as ['source' => $source, 'elements' => $sourceElements]) {
            $source->preload($sourceElements);
        }
        // When each page next refreshes, and its held IndexNow ping.
        $schedule = Plugin::getInstance()->getSchedule();
        $schedule->preload(array_map(static fn(Element $e): array => [(int)$e->id, (int)$e->siteId], $elements));

        try {
            // New pages' rows are written together at the end (see Inserts).
            Inserts::collect(function() use ($elements, $contentMayHaveChanged, $documents, $sitemapRows, $findings, $dependencies, $content, $loaded): void {
                foreach ($elements as $element) {
                    $key = "{$element->id}:{$element->siteId}";
                    // One page that fails (a broken field, an integration that
                    // throws) is logged and skipped: the batch's other pages are
                    // still stored, and the job doesn't retry them all.
                    try {
                        $this->resolveAndStoreOne($element, $contentMayHaveChanged, $key, $documents, $sitemapRows, $findings, $dependencies, $content, $loaded);
                    } catch (Throwable $e) {
                        Craft::error("LiveHand SEO: couldn't store the SEO tags of element {$element->id} in site {$element->siteId}: {$e}", 'livehand-seo');
                    }
                }
            });
        } finally {
            foreach ($bySource as ['source' => $source]) {
                $source->preload([]);
            }
            $schedule->preload([]);
        }
        // One job for the batch's new videos, not one per page.
        $videos->queueWanted();
    }

    /**
     * @param array<string, list<array<string, mixed>>> $documents
     * @param array<string, list<array<string, mixed>>> $sitemapRows
     * @param array<string, list<array<string, mixed>>> $findings
     * @param array<string, list<array<string, mixed>>> $dependencies
     * @param array<string, array{content: string|null, nested: list<list<mixed>>}> $content
     * @param array<string, true> $loaded
     */
    private function resolveAndStoreOne(Element $element, bool $contentMayHaveChanged, string $key, array $documents, array $sitemapRows, array $findings, array $dependencies, array $content, array $loaded): void
    {
        $this->resolveAndStore($element, $contentMayHaveChanged, [
            'document' => $documents[$key][0] ?? false,
            'sitemapRow' => $sitemapRows[$key][0] ?? false,
            'findings' => $findings[$key] ?? [],
            'dependencies' => array_column($dependencies[$key] ?? [], 'dependency'),
            // Loaded and absent means the page has no content row.
            'content' => isset($loaded[$key]) ? ($content[$key] ?? self::NO_CONTENT) : null,
        ]);
    }

    /**
     * Resolves one page and stores what changed: its document, sitemap row,
     * findings and dependencies.
     *
     * @param bool $contentMayHaveChanged false for a batched refresh after a
     *     defaults or rules change: the page's content is then taken to be
     *     what was stored, without reading it again. Saves queue their own
     *     job, which hashes it.
     * @param array{document: array<string, mixed>|false, sitemapRow: array<string, mixed>|false, findings: list<array<string, mixed>>, dependencies: list<string>, content?: array{content: string|null, nested: list<list<mixed>>}|null}|null $stored
     *     what's stored for the page, if already loaded (see resolveAndStoreMany())
     */
    public function resolveAndStore(ElementInterface $element, bool $contentMayHaveChanged = true, ?array $stored = null): ?SeoDocument
    {
        $this->viewed = null;
        if (!$element instanceof Element || !$this->shouldHaveDocument($element)) {
            return null;
        }

        $where = ['elementId' => $element->id, 'siteId' => $element->siteId];
        $existing = $stored !== null
            ? $stored['document']
            : ((new Query())->select(self::STORED_COLUMNS)->from(Table::DOCUMENTS)->where($where)->one() ?: false);
        [$pageContentHash, $contentChangedAt] = $this->contentState($element, $existing, $contentMayHaveChanged, $stored['content'] ?? null);

        $subject = new ElementSubject($element, contentChangedAt: $contentChangedAt);
        $resolution = $this->resolve($element, $subject);
        $document = $resolution->document;
        $hash = $document->hash();
        $url = ElementUrls::of($element);
        // Its translations, resolved next, ask whether this version is indexable.
        $this->indexable["{$element->id}:{$element->siteId}"] = self::indexableDocument($document, $url);

        // The images its sitemap entry lists (an indexable page's): found
        // now, so their assets are among the dependencies stored next.
        // Rows are kept while sitemaps are off too, so turning them on
        // needs no rebuild.
        if ($this->indexable["{$element->id}:{$element->siteId}"]) {
            Visitor::of($element->getSite(), $subject->contentImages(...));
        }
        // Parent pages and images this document shows: changes there refresh it.
        Plugin::getInstance()->getDependencies()->store((int)$element->id, (int)$element->siteId, $subject->dependencies(), $stored['dependencies'] ?? null);
        // Videos in its content their video sites haven't been asked about
        // yet (a batch queues them once, at its end).
        if ($stored === null) {
            Plugin::getInstance()->getVideos()->queueWanted();
        }
        // A sale that starts or ends later changes the page without a save.
        $this->scheduleNextChange($element);

        // The page's own content differs from what was stored (or nothing was): for IndexNow.
        $contentChanged = !$existing || $existing['contentHash'] !== $pageContentHash;
        Plugin::getInstance()->getSitemaps()->storeRow($element, $document, $pageContentHash, $contentChangedAt, $stored !== null ? $stored['sitemapRow'] : null, $hash, $subject, $contentChanged);

        // SEO checks: the page's own findings, and the facts duplicate checks compare.
        // Content images without alt text are checked on indexable pages only.
        $altGaps = $this->indexable["{$element->id}:{$element->siteId}"] ? $subject->altGaps() : [];
        Plugin::getInstance()->getFindings()->store((int)$element->id, (int)$element->siteId, $resolution, $url, $stored['findings'] ?? null, $altGaps, self::emptyFields($element, $document));
        $facts = Findings::facts($document, $url);

        $rulesVersion = $this->rulesVersion();
        $content = ['contentHash' => $pageContentHash, 'contentChangedAt' => Db::prepareDateForDb($contentChangedAt)];
        // The whole row, written with the batch's other rows (see Inserts).
        $values = static fn(): array => [
            'elementId' => $element->id,
            'siteId' => $element->siteId,
            'hash' => $hash,
            'rulesVersion' => $rulesVersion,
            // Only the document: page views render it (see headHtml()).
            'document' => self::packDocument($document),
            'computedAt' => Db::prepareDateForDb(new DateTime()),
        ] + $content + $facts;
        if ($existing && $existing['hash'] === $hash) {
            $changes = [];
            if ($existing['rulesVersion'] !== $rulesVersion) {
                // Same output under the new rules: only the stamp (and the facts) change.
                $changes = ['rulesVersion' => $rulesVersion] + $facts;
            }
            if ($existing['contentHash'] !== $content['contentHash'] || $existing['contentChangedAt'] !== $content['contentChangedAt']) {
                $changes += $content;
            }
            if ($changes !== []) {
                // Only these columns change; the rest is there in case the
                // row went meanwhile.
                Inserts::upsert(Table::DOCUMENTS, $values(), ['elementId', 'siteId'], array_keys($changes));
            }

            return $document;
        }

        Inserts::upsert(Table::DOCUMENTS, $values(), ['elementId', 'siteId']);
        // Its title or description may now match (or no longer match) another page's.
        Findings::countsChanged();
        // New output for a page a static cache may hold (right after the
        // plugin is installed, every page is cached without its tags).
        StaticCaches::changed($element);

        return $document;
    }

    /**
     * The page's own content as a hash, and when it last changed: what JSON-LD
     * dateModified and sitemap lastmod use, so a resave that changes nothing
     * moves neither.
     *
     * @param array<string, mixed>|false $existing the stored document
     * @param array{content: string|null, nested: list<list<mixed>>}|null $source the page's content as stored, if already loaded (see contentSources())
     * @return array{string, DateTimeImmutable}
     */
    private function contentState(Element $element, array|false $existing, bool $contentMayHaveChanged, ?array $source = null): array
    {
        $storedHash = $existing ? $existing['contentHash'] : null;
        $storedAt = $existing && $existing['contentChangedAt'] ? DateTimeHelper::toDateTime($existing['contentChangedAt']) : null;
        $storedAt = $storedAt ? DateTimeImmutable::createFromInterface($storedAt) : null;
        if (!$contentMayHaveChanged && is_string($storedHash) && $storedAt !== null) {
            return [$storedHash, $storedAt];
        }

        $source ??= $this->contentSources([$element])["{$element->id}:{$element->siteId}"] ?? self::NO_CONTENT;
        $hash = self::pageContentHash($element, $source);
        $updated = DateTimeImmutable::createFromInterface($element->dateUpdated ?? new DateTime());
        if (!is_string($storedHash) || $storedAt === null) {
            return [$hash, $updated]; // first time: its last save is the best guess
        }
        if ($hash === $storedHash) {
            return [$hash, $storedAt];
        }

        // Changed. If the page was saved since, that save is when; if not, a
        // nested entry (a Matrix block) changed without saving it: now.
        return [$hash, $updated > $storedAt ? $updated : new DateTimeImmutable()];
    }

    /** A page with no stored content row (see contentSources()). */
    private const NO_CONTENT = ['content' => null, 'nested' => []];

    /** How deep nested entries are followed (a Matrix block in a Matrix block in …). */
    private const MAX_NESTING = 8;

    /**
     * The page's own content: title, slug, URI and its field values as
     * stored, nested entries included.
     *
     * It tells changes apart, it doesn't guard secrets: a fast 128-bit
     * digest, then SHA-256 of that for the stored 64-character form. SHA-256
     * of the content itself (often several KB) cost more than resolving.
     *
     * @param array{content: string|null, nested: list<list<mixed>>} $source
     */
    private static function pageContentHash(Element $element, array $source): string
    {
        $nested = $source['nested'];
        foreach ($nested as $i => $row) {
            $nested[$i][7] = self::withoutEmptyValues(is_string($row[7] ?? null) ? $row[7] : null);
        }

        return hash('sha256', hash('xxh128', Json::encode([
            $element->title,
            $element->slug,
            $element->uri,
            self::withoutEmptyValues($source['content']),
            $nested,
        ]), true));
    }

    /**
     * Stored field values without empty ones. When Craft re-saves a page it
     * writes an empty relation field (assets, entries) as [], and a
     * Lightswitch that's off as false, in another site's values where it
     * wrote nothing before, so a save that changes nothing would count as a
     * change. Values with nothing empty are returned as they are, so their
     * hash is what it always was.
     */
    private static function withoutEmptyValues(?string $content): ?string
    {
        if ($content === null || (!str_contains($content, '[]') && !str_contains($content, 'null') && !str_contains($content, '""') && !str_contains($content, 'false'))) {
            return $content;
        }
        $values = json_decode($content, true);
        if (!is_array($values) || array_is_list($values)) {
            return $content;
        }
        // false: a Lightswitch that's off, written for the first time on a re-save.
        $kept = array_filter($values, static fn(mixed $value): bool => $value !== [] && $value !== null && $value !== '' && $value !== false);
        if (count($kept) === count($values)) {
            return $content;
        }

        return $kept === [] ? null : Json::encode($kept);
    }

    /**
     * Each page's field values as Craft stores them, read straight from the
     * database: Craft keeps an element's field values (relations included)
     * as one JSON column per site, so this costs a query for all pages
     * instead of serializing every field of each (the slowest part of
     * resolving a page). Nested entries (Matrix blocks, at any depth up to
     * MAX_NESTING) add their place, status, title, slug and field values,
     * a query per level. Their dates aren't used: saving a page re-saves
     * its blocks, and a save that changes nothing mustn't count.
     *
     * @param list<Element> $elements
     * @return array<string, array{content: string|null, nested: list<list<mixed>>}> by "elementId:siteId"
     */
    private function contentSources(array $elements): array
    {
        $ids = array_values(array_unique(array_map(static fn(Element $e): int => (int)$e->id, $elements)));
        $siteIds = array_values(array_unique(array_map(static fn(Element $e): int => (int)$e->siteId, $elements)));
        $sources = [];
        $rows = (new Query())
            ->select(['elementId', 'siteId', 'content'])
            ->from(CraftTable::ELEMENTS_SITES)
            ->where(['elementId' => $ids, 'siteId' => $siteIds])
            ->all();
        foreach ($rows as $row) {
            $sources["{$row['elementId']}:{$row['siteId']}"] = ['content' => $row['content'] !== null ? (string)$row['content'] : null, 'nested' => []];
        }

        // Level by level: which pages each owner belongs to.
        $pagesOf = array_combine($ids, array_map(static fn(int $id): array => [$id], $ids));
        $owners = $ids;
        for ($depth = 0; $owners !== [] && $depth < self::MAX_NESTING; $depth++) {
            $rows = (new Query())
                ->select(['o.ownerId', 'o.elementId', 'o.sortOrder', 'e.enabled', 'es.siteId', 'es.enabled AS siteEnabled', 'es.title', 'es.slug', 'es.content'])
                ->from(['o' => CraftTable::ELEMENTS_OWNERS])
                ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[o.elementId]]')
                ->innerJoin(['es' => CraftTable::ELEMENTS_SITES], '[[es.elementId]] = [[o.elementId]]')
                ->where([
                    'o.ownerId' => $owners,
                    'es.siteId' => $siteIds,
                    'e.dateDeleted' => null,
                    'e.draftId' => null,
                    'e.revisionId' => null,
                ])
                ->orderBy(['o.ownerId' => SORT_ASC, 'o.sortOrder' => SORT_ASC, 'o.elementId' => SORT_ASC])
                ->all();
            $next = [];
            foreach ($rows as $row) {
                $ownerId = (int)$row['ownerId'];
                $nestedId = (int)$row['elementId'];
                foreach ($pagesOf[$ownerId] ?? [] as $pageId) {
                    $key = "{$pageId}:{$row['siteId']}";
                    if (isset($sources[$key])) {
                        $sources[$key]['nested'][] = [$ownerId, $nestedId, (int)$row['sortOrder'], (bool)$row['enabled'], (bool)$row['siteEnabled'], $row['title'], $row['slug'], $row['content']];
                    }
                    if (!in_array($pageId, $next[$nestedId] ?? [], true)) {
                        $next[$nestedId][] = $pageId;
                    }
                }
            }
            $pagesOf = $next;
            $owners = array_keys($next);
        }

        return $sources;
    }

    /**
     * A deleted page (trashed or gone) keeps nothing in any site: no stored
     * tags, no sitemap or llms.txt entry, no findings. Restoring it
     * resolves it again.
     */
    public function forgetDeleted(ElementInterface $element): void
    {
        if (!$element instanceof Element || $element->id === null || ElementHelper::isDraftOrRevision($element)) {
            return;
        }

        $siteIds = (new Query())
            ->select(['siteId'])
            ->distinct()
            ->from(Table::DOCUMENTS)
            ->where(['elementId' => $element->id])
            ->column();
        Db::delete(Table::DOCUMENTS, ['elementId' => $element->id]);
        Plugin::getInstance()->getSitemaps()->deleteRowsOf((int)$element->id);
        if ($element::hasUris()) {
            // Once per request, however many pages a bulk delete removes.
            Plugin::getInstance()->getSitemaps()->invalidateLater();
        }
        Findings::countsChanged();
        foreach ($siteIds as $siteId) {
            Plugin::getInstance()->getFindings()->forget((int)$element->id, (int)$siteId);
        }
    }

    /**
     * Removes what's stored for every trashed element: its documents,
     * sitemap rows and findings, as forgetDeleted() does for one. Deleting a
     * section or category group trashes its pages without an event per
     * page, so this runs after those and with garbage collection. Restoring
     * a page fires its own event, which stores it again.
     *
     * @return int how many elements were forgotten
     */
    public function forgetTrashed(): int
    {
        // Starts from the trashed elements (usually few) rather than walking
        // every stored row: each table is only probed by elementId.
        $has = static fn(string $table): array => ['exists', (new Query())->from(['t' => $table])->where('[[t.elementId]] = [[e.id]]')];
        $ids = array_map('intval', (new Query())
            ->select(['e.id'])
            ->from(['e' => CraftTable::ELEMENTS])
            ->where(['not', ['e.dateDeleted' => null]])
            ->andWhere(['or', $has(Table::DOCUMENTS), $has(Table::SITEMAP_ROWS), $has(Table::FINDINGS)])
            ->column());
        if ($ids === []) {
            return 0;
        }

        $plugin = Plugin::getInstance();
        foreach (array_chunk($ids, 500) as $chunk) {
            Db::delete(Table::DOCUMENTS, ['elementId' => $chunk]);
            Db::delete(Table::FINDINGS, ['elementId' => $chunk]);
            // Also tells IndexNow the listed pages are gone.
            $plugin->getSitemaps()->deleteRowsOfMany($chunk);
        }
        $plugin->getSitemaps()->invalidateLater();
        Findings::countsChanged();

        return count($ids);
    }

    /**
     * Removes what's stored for these elements in sites where they no longer
     * have a page: their URL is gone (the section stopped having URLs
     * there) or only a place on another page now, or they are gone (the
     * section left the site).
     *
     * @param list<int>|null $elementIds null checks all elements after a gap in saves
     * @param list<int>|null $siteIds
     */
    public function forgetWithoutUrl(?array $elementIds, ?array $siteIds = null): void
    {
        if ($elementIds === [] || $siteIds === []) {
            return;
        }
        $gone = (new Query())
            ->select(['d.elementId', 'd.siteId'])
            ->from(['d' => Table::DOCUMENTS])
            ->leftJoin(['es' => CraftTable::ELEMENTS_SITES], '[[es.elementId]] = [[d.elementId]] AND [[es.siteId]] = [[d.siteId]]')
            // See ElementUrls::isPage().
            ->where(['or', ['es.uri' => null], ['es.uri' => ''], ['like', 'es.uri', '#']])
            ->andFilterWhere(['d.elementId' => $elementIds, 'd.siteId' => $siteIds])
            ->all();
        foreach ($gone as $row) {
            $where = ['elementId' => (int)$row['elementId'], 'siteId' => (int)$row['siteId']];
            Db::delete(Table::DOCUMENTS, $where);
            Plugin::getInstance()->getSitemaps()->deleteRow($where['elementId'], $where['siteId']);
            Plugin::getInstance()->getFindings()->forget($where['elementId'], $where['siteId']);
        }
        if ($gone !== []) {
            Findings::countsChanged();
        }
    }

    /**
     * Identifies the rules that produce stored documents: RULES_REVISION and
     * a fingerprint of the settings that change every page's output. Rows
     * stamped with anything else are stale. Not the plugin version: an
     * update that changes no output shouldn't re-resolve every page. The
     * fingerprint catches settings changed in config/livehand-seo.php,
     * which (unlike CP changes) fire no project config event.
     */
    public function rulesVersion(): string
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $inputs = [
            $settings->titleSeparator,
            $this->structuredDataEnabled(),
            // Whether sitemap rows list videos: an edition change re-resolves them.
            $plugin->hasFeature(Feature::VideoSitemap),
            // Whether pages describe the videos in their content.
            $plugin->getVideos()->isEnabled(),
            // Whether robots header rules apply at all (an edition change).
            $plugin->hasFeature(Feature::XRobotsTagRules),
            $settings->largeImagePreviews,
        ];
        // Not the rules themselves: a change there refreshes only the
        // pages it matches (see Crawl::handleChangedRobotsHeaders()).

        return 'r' . self::RULES_REVISION . '.' . substr(md5(json_encode($inputs, JSON_THROW_ON_ERROR)), 0, 8);
    }

    /**
     * After a plugin update that changes the rules (see RULES_REVISION), or a
     * settings change in config/livehand-seo.php, re-resolves documents
     * stored under older rules.
     * Runs once per rules version (cached, under a lock), so it costs one
     * cache read on later requests. Never runs before the plugin's
     * migrations have: the rulesVersion column may not exist yet.
     *
     * @return int how many refresh jobs were queued
     */
    public function refreshIfRulesChanged(): int
    {
        $plugin = Plugin::getInstance();
        if (!Craft::$app->getIsInstalled() || !$plugin->isInstalled || Craft::$app->getPlugins()->isPluginUpdatePending($plugin)) {
            return 0;
        }

        $cache = Craft::$app->getCache();
        $rulesVersion = $this->rulesVersion();
        if ($cache->get(self::RULES_CHECK_CACHE_KEY) === $rulesVersion) {
            return 0;
        }

        $mutex = Craft::$app->getMutex();
        $lock = 'livehand-seo:rules-check';
        if (!$mutex->acquire($lock)) {
            return 0; // another request is checking
        }

        try {
            if ($cache->get(self::RULES_CHECK_CACHE_KEY) === $rulesVersion) {
                return 0;
            }
            $queued = $this->queueStaleRefreshes();
            $cache->set(self::RULES_CHECK_CACHE_KEY, $rulesVersion, 0);

            return $queued;
        } finally {
            $mutex->release($lock);
        }
    }

    /**
     * Queues one batched refresh per element type that has stale documents.
     * The job re-resolves every page of that type; unchanged ones only get
     * their stamp updated.
     */
    private function queueStaleRefreshes(): int
    {
        $rulesVersion = $this->rulesVersion();
        $types = (new Query())
            ->select(['elements.type'])
            ->distinct()
            ->from(['documents' => Table::DOCUMENTS])
            ->innerJoin(['elements' => CraftTable::ELEMENTS], '[[elements.id]] = [[documents.elementId]]')
            ->where(['or', ['documents.rulesVersion' => null], ['not', ['documents.rulesVersion' => $rulesVersion]]])
            ->column();

        $queued = 0;
        foreach ($types as $type) {
            if (is_string($type) && is_subclass_of($type, ElementInterface::class) && $type::hasUris()) {
                RefreshDocuments::queue([
                    'elementType' => $type,
                    'description' => Craft::t('livehand-seo', 'Updating SEO tags after a plugin update'),
                ]);
                $queued++;
            }
        }

        if ($queued > 0) {
            Craft::info("Queued {$queued} SEO refresh job(s) for documents stored under older rules.", __METHOD__);
        }

        return $queued;
    }

    /**
     * The head HTML for a page view. Exactly one indexed query when the
     * document exists; rendering it takes a few hundredths of a millisecond.
     */
    public function headHtml(ElementInterface $element): ?string
    {
        if (!$element instanceof Element || $element->id === null || $element->siteId === null || !ElementUrls::isPage($element)) {
            return null;
        }
        // Live Preview, preview links and drafts show the page as it is now, so
        // editors see the tags their changes give. Nothing is stored for them.
        $request = Craft::$app->getRequest();
        $preview = ElementHelper::isDraftOrRevision($element) || ($request instanceof Request && $request->getIsPreview());
        $stored = $preview
            ? FailSafe::run(
                "resolving the SEO tags of a preview of element {$element->id}",
                fn() => self::isShown($element)
                    ? Visitor::withPage($element->getSite(), fn() => $this->resolve($element)->document)
                    : $this->resolve($element)->document,
            )
            : $this->storedForView($element);
        if ($stored === null) {
            return null;
        }
        // Page 2 onwards of a paginated listing is a page of its own.
        $pageNum = $request instanceof Request && !$request->getIsConsoleRequest() ? $request->getPageNum() : 1;
        if ($pageNum > 1 && ($ownUrl = ElementUrls::of($element)) !== null) {
            $stored = $stored->forPage($pageNum, $ownUrl, self::pageUrl($pageNum));
        }
        // What the page's template set (seo.set(), …): never stored.
        if ($this->overrides !== null) {
            $stored = $this->overrides->applyTo($stored);
        }
        $html = $this->getRenderer()->render($this->forcesNoindex() ? $stored->withRobots(Robots::noindex()) : $stored);
        if ($preview) {
            return $html;
        }
        // Its Markdown version, for AI tools (not part of the stored document: it follows the setting).
        $markdownLink = Plugin::getInstance()->getMarkdown()->alternateLink($element, $stored);

        return $markdownLink !== '' ? $html . "\n" . $markdownLink : $html;
    }

    /**
     * Turns a page's URL into its page $page, as Craft's paginate builds it:
     * `/blog/p2` with the default page trigger, `/blog?page=2` with `?page`.
     *
     * @return Closure(string): string
     */
    private static function pageUrl(int $page): Closure
    {
        $trigger = Craft::$app->getConfig()->getGeneral()->getPageTrigger();
        if (str_starts_with($trigger, '?')) {
            $param = trim(substr($trigger, 1), '=');

            return static fn(string $url): string => UrlHelper::urlWithParams($url, [$param => $page]);
        }

        return static function(string $url) use ($trigger, $page): string {
            [$base, $query] = array_pad(explode('?', $url, 2), 2, null);

            return rtrim($base, '/') . '/' . $trigger . $page . ($query !== null ? '?' . $query : '');
        };
    }

    /**
     * The page being viewed's stored document, loaded once per request:
     * serving its Markdown version by Accept header and its head tags both
     * ask (see Markdown::negotiate()).
     */
    public function storedForView(Element $element): ?SeoDocument
    {
        $key = "{$element->id}:{$element->siteId}";
        if ($this->viewed !== null && $this->viewed[0] === $key) {
            return $this->viewed[1];
        }
        $document = $this->documents([$element], false, false)[$key] ?? $this->makeForView($element);
        $this->viewed = [$key, $document];

        return $document;
    }

    /**
     * The tags of a page that's viewed before anything is stored for it,
     * made with the page itself (see Visitor::withPage()). A visitor's are
     * stored. Someone who's logged in can see things that others don't, so
     * theirs are only for this view, and a job makes those for everyone.
     */
    private function makeForView(Element $element): ?SeoDocument
    {
        $key = "{$element->id}:{$element->siteId}";
        $site = $element->getSite();
        $store = fn(): ?SeoDocument => $this->documents([$element], false)[$key] ?? null;
        if (!self::isShown($element)) {
            return $store();
        }
        if (!$this->shouldHaveDocument($element) || Visitor::hasToken()) {
            // Made with the page, its tags would have the token in every address.
            $document = $store();
        } elseif (Visitor::isHere($site)) {
            $document = Visitor::withPage($site, $store);
        } else {
            // Its save has queued one already, as a rule. Once an hour is enough, however many look at it.
            if (Craft::$app->getCache()->add("livehand-seo:viewed:{$key}", true, 3600)) {
                $this->queueOne((int)$element->id, (int)$element->siteId);
            }
            $document = FailSafe::run(
                "resolving the SEO tags of element {$element->id} in site {$element->siteId}",
                fn() => Visitor::withPage($site, fn() => $this->resolve($element)->document),
            );
        }
        // Craft shows a page after EVENT_AFTER_REQUEST, which does this for everything else.
        FailSafe::run('queueing what a page view left to do', function(): void {
            Plugin::getInstance()->getIndexNow()->flush();
            $this->flushQueued();
        });

        return $document;
    }

    /** Whether this request shows this very page. */
    private static function isShown(Element $element): bool
    {
        return Craft::$app->getUrlManager()->getMatchedElement() === $element;
    }

    /** A page's document as it's served (see documents()), or null if the element has no page. */
    public function document(ElementInterface $element): ?SeoDocument
    {
        return $this->documents([$element])["{$element->id}:{$element->siteId}"] ?? null;
    }

    /**
     * Pages' documents as they're served: what's stored, in one query for
     * the lot. A page with nothing stored yet (or not since an update) is
     * resolved now and stored; one viewed before its save's job ran counts
     * as that save. Drafts and revisions are resolved as they are and never
     * stored. Elements without a page of their own are left out.
     *
     * @param list<ElementInterface> $elements
     * @param bool $asServed false for the documents as stored, without
     *     the noindex every page gets outside production
     * @return array<string, SeoDocument> keyed "elementId:siteId"
     */
    public function documents(array $elements, bool $asServed = true, bool $resolveMissing = true): array
    {
        $documents = [];
        $stored = [];
        foreach ($elements as $element) {
            if (!$element instanceof Element || $element->id === null || $element->siteId === null || !ElementUrls::isPage($element)) {
                continue;
            }
            $key = "{$element->id}:{$element->siteId}";
            if (ElementHelper::isDraftOrRevision($element)) {
                $draft = FailSafe::run(
                    "resolving the SEO tags of draft {$element->id}",
                    fn() => $this->resolve($element)->document,
                );
                if ($draft !== null) {
                    $documents[$key] ??= $draft;
                }
            } else {
                $stored[$key] = $element;
            }
        }

        if ($stored !== []) {
            $rows = (new Query())
                ->select(['elementId', 'siteId', 'document'])
                ->from(Table::DOCUMENTS)
                ->where([
                    'elementId' => array_values(array_unique(array_map(static fn(Element $e): int => (int)$e->id, $stored))),
                    'siteId' => array_values(array_unique(array_map(static fn(Element $e): int => (int)$e->siteId, $stored))),
                ])
                ->all();
            foreach ($rows as $row) {
                $key = "{$row['elementId']}:{$row['siteId']}";
                if (isset($stored[$key]) && ($document = self::unpackDocument($row['document'])) !== null) {
                    $documents[$key] = $document;
                    unset($stored[$key]);
                }
            }
        }
        if ($resolveMissing && $stored !== []) {
            Plugin::getInstance()->getIndexNow()->collecting(function() use ($stored, &$documents): void {
                foreach ($stored as $key => $element) {
                    $document = $this->resolveInline($element);
                    if ($document !== null) {
                        $documents[$key] = $document;
                    }
                }
            });
        }

        // Runtime patch: never let a non-production environment be indexed,
        // even when its database was copied from production.
        if ($asServed && $this->forcesNoindex()) {
            $documents = array_map(static fn(SeoDocument $d): SeoDocument => $d->withRobots(Robots::noindex()), $documents);
        }

        return $documents;
    }

    /**
     * Resolves and stores a page being viewed with nothing stored yet. If
     * storing fails (a database hiccup, two requests storing the page at
     * once), the page still gets its tags, resolved without storing; if
     * resolving fails too, it gets none. Either way the page is served, and
     * the failure is logged.
     */
    private function resolveInline(Element $element): ?SeoDocument
    {
        $page = "element {$element->id} in site {$element->siteId}";
        $stored = FailSafe::run("storing the SEO tags of {$page}", fn() => $this->resolveAndStore($element), false);
        if ($stored !== false) {
            return $stored;
        }

        return FailSafe::run(
            "resolving the SEO tags of {$page}",
            fn() => $this->resolve($element)->document,
        );
    }

    /**
     * A document as stored: its JSON, compressed. A page's document is about
     * 4 KB of JSON that compresses to about 1 KB. (A json column can't be
     * compressed, and its rows grew past what MySQL keeps inline, so each
     * took 20 KB or more on disk.) Text, not binary, so every database
     * Craft supports stores it the same way.
     */
    public static function packDocument(SeoDocument $document): string
    {
        $json = json_encode($document->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return self::PACKED_PREFIX . base64_encode((string)gzdeflate($json, 6));
    }

    /**
     * The stored document's data, or null if there's none or it can't be read.
     *
     * @return array<string, mixed>|null
     */
    public static function unpackDocumentData(mixed $packed): ?array
    {
        if (!is_string($packed) || !str_starts_with($packed, self::PACKED_PREFIX)) {
            return null;
        }
        $compressed = base64_decode(substr($packed, strlen(self::PACKED_PREFIX)), true);
        $json = $compressed === false ? false : @gzinflate($compressed);
        $data = is_string($json) ? json_decode($json, true) : null;

        return is_array($data) ? $data : null;
    }

    /** The stored document, or null if there's none or it can't be read. */
    public static function unpackDocument(mixed $packed): ?SeoDocument
    {
        $data = self::unpackDocumentData($packed);

        return $data !== null ? SeoDocument::fromArray($data) : null;
    }

    /** Marks the packed format, so a later one can be told apart. */
    private const PACKED_PREFIX = 'z1:';

    /**
     * Data for the SEO field's live preview: what each input falls back to
     * when left blank, and the trace behind every current value. Works for
     * drafts and unsaved entries too (nothing is stored).
     *
     * @return array{
     *     defaults: array{title: ?string, description: ?string, ogTitle: ?string, ogDescription: ?string, noindex: bool, nofollow: bool},
     *     url: ?string,
     *     siteName: string,
     *     image: ?string,
     *     trace: array<string, list<array<string, ?string>>>, each entry with layer, display, source and editUrl,
     *     schema: array{types: list<string>, issues: list<array{type: string, path: string, severity: string, message: string}>, json: string}|null,
     *     findings: list<array<string, mixed>>|null, presented by FindingText; null when checks are off
     * }
     */
    public function preview(Element $element): array
    {
        $type = self::typeOf($element);
        $subject = new ElementSubject($element);
        $site = SiteContexts::fromSite($element->getSite());

        $full = $this->resolveNow($element, subject: $subject);
        $base = $this->resolveNow($element, withOverrides: false, subject: $subject);

        // Where each defaults layer is edited, for "Change this default" links.
        $editUrls = [self::LAYER_SITE_DEFAULTS => 'livehand/seo/defaults/sites/' . $element->getSite()->handle];
        if ($type instanceof EntryType) {
            $editUrls[self::entryTypeLayerName($type)] = 'livehand/seo/defaults/entry-types/' . $type->id;
        } elseif ($type instanceof CategoryGroup) {
            $editUrls[self::categoryGroupLayerName($type)] = 'livehand/seo/defaults/category-groups/' . $type->id;
        } elseif ($type instanceof PageGroup) {
            $editUrls[$type->layerName()] = $type->defaultsUrl();
        }

        return $this->presentPreview($full, $base, $editUrls, Plugin::getInstance()->getDefaults()->excludesFromSitemap($element)) + [
            // New entries have a temporary slug until first saved; show the
            // site's address rather than "/blog/__temp_…".
            'url' => ElementHelper::isTempSlug($element->slug) ? ($site->baseUrl ?: null) : $element->getUrl(),
            'siteName' => $site->name,
            'findings' => $this->presentFindings($full, $element),
        ];
    }

    /**
     * The same for a page without an entry, with the values it has now or
     * the ones somebody just entered.
     *
     * @return array<string, mixed>
     */
    public function previewPage(Site $site, TemplatePage $page): array
    {
        $full = $this->resolvePage($site, $page);
        $editUrls = [self::LAYER_SITE_DEFAULTS => 'livehand/seo/defaults/sites/' . $site->handle];
        $findings = Plugin::getInstance()->getFindings();

        $base = $this->resolvePage($site, $page, withOverrides: false);

        return $this->presentPreview($full, $base, $editUrls, Plugin::getInstance()->getDefaults()->siteExcludesFromSitemap($site)) + [
            'url' => TemplatePages::url($page),
            'siteName' => $this->siteContext($site)->name,
            'findings' => $findings->isChecking() ? array_map(
                static fn(Finding $finding): array => FindingText::present($finding->toArray()),
                $findings->ofTemplatePage($page, $full),
            ) : null,
        ];
    }

    /**
     * @param array<string, string|null> $editUrls where each layer of defaults is edited, by its name
     * @return array<string, mixed>
     */
    private function presentPreview(Resolution $full, Resolution $base, array $editUrls, bool $isExcludedByDefault): array
    {
        $defaults = $base->document;
        $trace = [];
        foreach ([
            'title' => DocumentField::Title,
            'description' => DocumentField::Description,
            'ogTitle' => DocumentField::OgTitle,
            'ogDescription' => DocumentField::OgDescription,
            'canonical' => DocumentField::Canonical,
            'robots' => DocumentField::Robots,
        ] as $key => $field) {
            $trace[$key] = array_map(
                static fn(TraceEntry $entry): array => $entry->toArray() + ['editUrl' => $editUrls[$entry->layer] ?? null],
                $full->trace->entries($field),
            );
        }

        return [
            'defaults' => [
                'title' => $defaults->title,
                'description' => $defaults->description,
                // Social values a defaults layer set explicitly. Null means
                // "falls back to the page title/description", which the
                // preview then takes from the (possibly overridden) inputs.
                'ogTitle' => $base->trace->winner(DocumentField::OgTitle) !== null ? $defaults->openGraph?->title : null,
                'ogDescription' => $base->trace->winner(DocumentField::OgDescription) !== null ? $defaults->openGraph?->description : null,
                'noindex' => !$defaults->robots->index,
                'nofollow' => !$defaults->robots->follow,
                'excludeFromSitemap' => $isExcludedByDefault,
            ],
            'image' => $full->document->openGraph?->image?->url,
            'trace' => $trace,
            'schema' => $this->schemaSummary($full->document),
        ];
    }

    /**
     * What a page's tags would be without its SEO field: what the field's
     * inputs show as their defaults. Resolved now, never stored.
     */
    public function defaultsDocument(Element $element): SeoDocument
    {
        return $this->resolveNow($element, withOverrides: false)->document;
    }

    /**
     * What the SEO checks find on an element as it is now (a draft
     * included), presented for the control panel; null when checks are off.
     * For the entry sidebar, which doesn't need the rest of preview().
     *
     * @return list<array<string, mixed>>|null
     */
    public function findings(Element $element): ?array
    {
        if (!Plugin::getInstance()->getFindings()->isChecking()) {
            return null;
        }
        return $this->presentFindings($this->resolveNow($element), $element);
    }

    /**
     * Null when checks are off, so the CP shows nothing rather than "nothing to fix".
     *
     * @return list<array<string, mixed>>|null
     */
    private function presentFindings(Resolution $full, Element $element): ?array
    {
        $findings = Plugin::getInstance()->getFindings();
        if (!$findings->isChecking()) {
            return null;
        }

        return array_map(
            static fn(Finding $finding): array => FindingText::present($finding->toArray()),
            $findings->forPage($full, ElementUrls::of($element), (int)$element->siteId, $element->getCanonicalId(), self::emptyFields($element, $full->document)),
        );
    }

    /**
     * For a page without a description or a picture: which fields they'd
     * come from, so the advice can name the empty one.
     *
     * @return array{description?: string, image?: string}
     */
    private static function emptyFields(Element $element, SeoDocument $document): array
    {
        return trim((string)$document->description) === '' || $document->openGraph?->image === null
            ? Plugin::getInstance()->getDefaults()->sourceFields($element)
            : [];
    }

    /**
     * What a page's structured data contains, and what Google's rules say
     * about it. Null when structured data is turned off.
     *
     * @return array{types: list<string>, issues: list<array{type: string, path: string, severity: string, message: string}>, json: string}|null
     */
    public function schemaSummary(SeoDocument $document): ?array
    {
        if (!$this->structuredDataEnabled()) {
            return null;
        }

        $types = [];
        foreach ($document->jsonLd as $node) {
            $type = $node['@type'] ?? null;
            foreach (is_array($type) ? $type : [$type] as $t) {
                if (is_string($t) && $t !== 'ImageObject' && !in_array($t, $types, true)) {
                    $types[] = $t;
                }
            }
        }

        return [
            'types' => $types,
            // Not the identity's: every page has it, and it's fixed in one place (Identity::gaps()).
            'issues' => array_map(static fn(SchemaIssue $issue): array => [
                'type' => $issue->type,
                'path' => $issue->path,
                'severity' => $issue->severity->value,
                'message' => $issue->message,
            ], array_values(array_filter(
                SchemaValidator::validate($document->jsonLd),
                static fn(SchemaIssue $issue): bool => !$issue->isAboutIdentity(),
            ))),
            'json' => (string)json_encode(
                ['@context' => 'https://schema.org', '@graph' => $document->jsonLd],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ),
        ];
    }

    /** The structured data an element would get now (nothing is stored). */
    public function schemaSummaryFor(Element $element): ?array
    {
        return $this->schemaSummary($this->resolveNow($element)->document);
    }

    /** Inserts the current page's head HTML (see currentHeadHtml()) before `</head>`, unless the template already output it. */
    public function injectIntoPage(string $html): string
    {
        if ($this->headRendered) {
            return $html;
        }
        $position = stripos($html, '</head>');
        if ($position === false) {
            return $html;
        }

        $element = Craft::$app->getUrlManager()->getMatchedElement();
        if ($element instanceof ElementInterface) {
            $head = $this->headHtml($element);
        } else {
            // A template without an element often writes its own title: keep
            // the page's, never output two.
            $head = $this->pageHeadHtml($html);
            $head = $head !== null ? TemplateTags::without($head, TemplateTags::in(substr($html, 0, $position))) : null;
        }
        if ($head === null || $head === '') {
            return $html;
        }

        return substr($html, 0, $position) . $head . "\n" . substr($html, $position);
    }

    /**
     * Names a page with no element behind it after its main heading, where
     * {{ seo.head }} output its tags: the heading comes later in the page,
     * so the template got them without one. They're replaced only when
     * they're still in the finished page to the letter: a template that
     * changed them keeps what it made of them.
     */
    public function namePage(string $html): string
    {
        if (Craft::$app->getUrlManager()->getMatchedElement() instanceof ElementInterface || stripos($html, '<h1') === false) {
            return $html;
        }
        $unnamed = (string)$this->pageHeadHtml();
        $position = $unnamed !== '' ? strpos($html, $unnamed) : false;

        return $position !== false
            ? substr_replace($html, (string)$this->pageHeadHtml($html), $position, strlen($unnamed))
            : $html;
    }

    /** The head tags for the current request: the matched element's, else the page's (see pageHeadHtml()). */
    public function currentHeadHtml(): ?string
    {
        $element = Craft::$app->getUrlManager()->getMatchedElement();

        return $element instanceof ElementInterface ? $this->headHtml($element) : $this->printedHead = $this->pageHeadHtml();
    }

    /**
     * The page without an entry on this view, if this is its first visit
     * today, if an admin is looking at it, or if its template sets tags
     * itself (those aren't kept, so nobody knows whether it's the first).
     * With what's known about its site's pages, and the tags as the template
     * got them (see TemplatePages::visited()).
     *
     * @return array{path: string, siteName: string, pages: SitePages, tags: string}|null
     */
    public function newPage(): ?array
    {
        return $this->newPage !== null ? $this->newPage + ['tags' => (string)$this->printedHead] : null;
    }

    /**
     * The head tags for a front-end page with no element behind it (a
     * template Craft routes to directly, a custom route): the site's
     * defaults, a canonical URL without the query string, and the site's
     * structured data. Null for anything but a successful front-end page.
     *
     * Cached per site and path, so serving it costs no queries. The key
     * includes the plugin's config, settings, edition and rules; saving an
     * asset drops the cache (a default image may have changed).
     *
     * @param string|null $page the finished page, to name the tags after its main heading
     */
    public function pageHeadHtml(?string $page = null): ?string
    {
        $request = Craft::$app->getRequest();
        if (!$request->getIsSiteRequest() || $request->getIsActionRequest() || Craft::$app->getResponse()->getStatusCode() !== 200) {
            return null;
        }

        $site = Craft::$app->getSites()->getCurrentSite();
        $path = trim($request->getPathInfo(), '/');
        $pageNum = $request->getPageNum();
        $rulesKey = $this->pageRulesKey($site);
        $key = self::pageHeadKey($rulesKey, $pageNum, $path);
        // Only pages that exist are cached: error pages (any address a bot
        // makes up) would add a cache entry each.
        $response = Craft::$app->getResponse();
        // Nor pages whose template set its own tags: those often follow the
        // query string (search results), which would add an entry per query.
        $cacheable = (!$response instanceof \craft\web\Response || $response->getStatusCode() === 200)
            && ($this->overrides === null || $this->overrides->isEmpty());
        $cache = Craft::$app->getCache();
        $kept = $cacheable ? $this->pageHeads[$key] ?? $cache->get($key) : null;
        if (!is_array($kept) || !isset($kept['siteName'], $kept['visited'], $kept['heads'])) {
            $kept = ['siteName' => $this->cachedPageRules($site, $rulesKey)->context->name, 'visited' => [], 'heads' => []];
        }
        // Once a day, a visit shows what the page is like (see newPage()).
        // One that can't, such as from a link with a query string, leaves
        // that to the next: people expect a page they opened in the list.
        // An admin's always does: they may have just changed the template.
        $today = gmdate('Y-m-d');
        $visitor = $pageNum === 1 ? TemplatePages::visitor() : null;
        $isAdmin = $visitor === TemplatePages::ADMIN;
        $isFirst = $visitor !== null && !in_array($today, [$kept['visited'][TemplatePages::ANYONE] ?? '', $kept['visited'][$visitor] ?? ''], true);
        if ($isFirst || $isAdmin) {
            $this->newPage = ['path' => $path, 'siteName' => $kept['siteName'], 'pages' => $this->cachedPageRules($site, $rulesKey)->pages];
        }
        if ($isFirst) {
            $kept['visited'][$isAdmin ? TemplatePages::ANYONE : $visitor] = $today;
        }
        // The home page is named after the site.
        $title = $page !== null && $path !== '' ? MainHeading::in($page, $kept['siteName']) : null;
        // Kept are the tags without a title and those with the last one. Not
        // one for each: a title that follows the query string or the visitor
        // ("Results for …") would add an entry each time.
        $head = $kept['heads'][(int)($title !== null)] ?? null;
        if ($head !== null && $head['title'] === $title && !$isFirst) {
            $this->pageHeads[$key] = $kept;

            return $head['html'];
        }

        $this->cachedPageRules($site, $rulesKey);
        $document = $this->pageDocument($site, $path, $title);
        if ($pageNum > 1) {
            $document = $document->forPage($pageNum, UrlHelper::siteUrl($path, null, null, $site->id), self::pageUrl($pageNum));
        }
        if ($this->overrides !== null) {
            $document = $this->overrides->applyTo($document);
            // Again, after the template's: it can't make a staging site indexable.
            $document = $this->forcesNoindex() ? $document->withRobots(Robots::noindex()) : $document;
        }
        $html = $this->getRenderer()->render($document);
        if ($cacheable) {
            $kept['heads'][(int)($title !== null)] = ['title' => $title, 'html' => $html];
            $this->pageHeads[$key] = $kept;
            $cache->set($key, $kept, 86400, $this->pageHeadTags());
        }

        return $html;
    }

    /**
     * The document for a page with no element behind it (see
     * pageHeadHtml()), at a path relative to the site's base URL.
     *
     * @param string|null $title the page's main heading, when it's known
     */
    public function pageDocument(Site $site, string $path, ?string $title = null): SeoDocument
    {
        $path = trim($path, '/');
        $rules = $this->pageRules($site);
        $listed = $rules->pages->listed[$path] ?? null;
        $document = $listed !== null
            ? $this->resolvePage($site, $listed, $title)->document
            : $this->getPageResolver($site, false)
                ->resolve(new PageSubject($site, UrlHelper::siteUrl($path, null, null, $site->id), $path, $rules->image, $title), $rules->context)
                ->document;

        return $this->forcesNoindex() ? $document->withRobots(Robots::noindex()) : $document;
    }

    /**
     * A listed page's tags as they are in production, and where each value
     * comes from.
     *
     * @param string|null $heading its main heading on this view, when it's known
     * @param bool $withOverrides false for what they'd be without the values entered for it
     */
    public function resolvePage(Site $site, TemplatePage $page, ?string $heading = null, bool $withOverrides = true): Resolution
    {
        $rules = $this->pageRules($site);
        $url = TemplatePages::url($page);
        $name = $page->label($heading);
        $home = $site->getBaseUrl();
        $above = $name !== null && $home !== null ? $rules->pages->above($page) : null;
        $subject = new PageSubject(
            $site,
            $url,
            $page->uri,
            $rules->image,
            $name,
            $page->overrides,
            $withOverrides && $page->overrides->ogImageRef !== null ? $this->pageImage($site, $page->overrides->ogImageRef) : null,
            $above !== null ? [
                new Crumb($site->getName(), (string)$home),
                ...array_map(static fn(TemplatePage $listed): Crumb => new Crumb((string)$listed->label(), TemplatePages::url($listed)), $above),
                new Crumb((string)$name, $url),
            ] : [],
        );
        $resolver = $withOverrides
            ? $this->getPageResolver($site, true)
            : new LayeredResolver($this->pageLayers($rules, true, withOverrides: false));

        return $resolver->resolve($subject, $rules->context);
    }

    /** The picture chosen for a page without an entry (an asset ID), found once an hour: such a page can be made on every view. */
    private function pageImage(Site $site, string $ref): ?Image
    {
        if (!ctype_digit($ref)) {
            return null;
        }

        return $this->getLookups()->remember("page-image:{$site->id}:{$ref}", fn(): ?Image => Craft::$app->getCache()->getOrSet(
            'livehand-seo:page-image:' . md5("{$site->id}:{$site->getBaseUrl()}:{$ref}"),
            function() use ($site, $ref): ?Image {
                $asset = AssetImages::find((int)$ref, (int)$site->id, $this->getLookups());

                return $asset !== null ? AssetImages::image($asset, $site, $this->getLookups()) : null;
            },
            3600,
            $this->pageHeadTags(),
        ));
    }

    public function markHeadRendered(): void
    {
        $this->headRendered = true;
    }

    public function isHeadRendered(): bool
    {
        return $this->headRendered;
    }

    /** The current request's template overrides (seo.set(), …), made on first use. */
    public function overrides(): PageOverrides
    {
        return $this->overrides ??= new PageOverrides();
    }

    private function forcesNoindex(): bool
    {
        return Plugin::getInstance()->getSettings()->noindexNonProduction && !SiteContexts::isProduction();
    }

    /**
     * The built-in layers, lowest priority first:
     *
     *   1. page URL and translations (canonical, hreflang)
     *   2. what the plugin settings say about every page
     *   3. site defaults: built-in title pattern, overridable per site (Defaults)
     *   4. entry-type (or category group, or product type) defaults
     *   5. the SEO field on the entry
     *   6. structured data (identity, WebSite, WebPage, breadcrumbs,
     *      article, custom JSON-LD), from the final values
     *
     * With $indexingOnly, only what decides whether the page is indexable
     * (its URL, robots and canonical): see isIndexable().
     *
     * @return list<Layer>
     */
    private function layers(
        Element $element,
        EntryType|CategoryGroup|PageGroup|null $type,
        bool $withOverrides = true,
        bool $indexingOnly = false,
    ): array {
        $defaults = Plugin::getInstance()->getDefaults();
        $site = $element->getSite();
        $wanted = static fn(array $config): array => $indexingOnly
            ? array_intersect_key($config, ['noindex' => true, 'nofollow' => true])
            : $config;

        $layers = [new SubjectLayer(), ...($indexingOnly ? [] : self::settingsLayers())];
        $this->addTemplateLayer($layers, self::LAYER_SITE_DEFAULTS, $wanted($defaults->effectiveSiteDefaults($site)));
        // The type's defaults with what this site sets differently on top.
        if ($type instanceof EntryType) {
            $this->addTemplateLayer($layers, self::entryTypeLayerName($type), $wanted($defaults->getEntryTypeDefaults($type->uid, $site->uid)));
        } elseif ($type instanceof CategoryGroup) {
            $this->addTemplateLayer($layers, self::categoryGroupLayerName($type), $wanted($defaults->getCategoryGroupDefaults($type->uid, $site->uid)));
        } elseif ($type instanceof PageGroup) {
            $config = $defaults->groupDefaults($type, $site->uid);
            if ($type->source->imageNote() !== null) {
                $config[Defaults::SOURCE_IMAGE_KEY] = true;
            }
            $this->addTemplateLayer($layers, $type->layerName(), $wanted($config));
        }
        if ($withOverrides) {
            $layers[] = new OverridesLayer();
        }
        // Per-path robots header rules win over the page's own settings.
        $robotsRules = Plugin::getInstance()->getCrawl()->robotsHeaderRules();
        if ($robotsRules->rules !== []) {
            $layers[] = new RobotsRulesLayer($robotsRules);
        }
        if (!$indexingOnly && $this->structuredDataEnabled()) {
            $layers[] = new StructuredDataLayer($this->schemaSettings($element, $type));
        }

        return $layers;
    }

    /** Whether pages get JSON-LD: the setting, and the edition. */
    public function structuredDataEnabled(): bool
    {
        $plugin = Plugin::getInstance();

        return $plugin->getSettings()->structuredDataEnabled && $plugin->hasFeature(Feature::StructuredData);
    }

    /**
     * The site group's identity, the page type (entry type's, category
     * group's or source group's, else the source's (Product for Commerce
     * products), else the site's,
     * else WebPage) and their custom JSON-LD. Invalid
     * custom JSON-LD is skipped (logged); the defaults screen validates it
     * before saving, so this only happens with hand-edited config.
     */
    private function schemaSettings(Element $element, EntryType|CategoryGroup|PageGroup|null $type): SchemaSettings
    {
        $plugin = Plugin::getInstance();
        $site = $element->getSite();
        $siteDefaults = $plugin->getDefaults()->getSiteDefaults($site->uid);
        $typeDefaults = $plugin->getDefaults()->typeDefaults($element);

        $pageType = PageType::tryFrom((string)($typeDefaults['schemaType'] ?? ''))
            ?? ($type instanceof PageGroup ? $type->source->defaultPageType() : null)
            ?? PageType::tryFrom((string)($siteDefaults['schemaType'] ?? ''))
            ?? PageType::WebPage;

        $custom = null;
        $json = $typeDefaults['jsonLd'] ?? null;
        if (is_string($json) && trim($json) !== '') {
            try {
                $custom = JsonLdTemplate::compile($json, $this->tokenEngine ??= new SafeTokenEngine());
            } catch (JsonLdError $e) {
                Craft::warning("Skipping custom JSON-LD for \"{$type?->name}\": {$e->getMessage()}", __METHOD__);
            }
        }

        // Products, events, …: their mapped properties, when the edition has them.
        $entity = null;
        if ($pageType->isEntity()) {
            if ($plugin->hasFeature(Feature::ExtendedSchema)) {
                // Mapped values first, then what the source fills in (Calendar: the event's dates).
                $properties = Defaults::schemaProperties($typeDefaults) + ($type instanceof PageGroup ? $type->source->defaultProperties($pageType) : []);
                $entity = EntityTemplate::compile($pageType, $properties, $this->tokenEngine ??= new SafeTokenEngine(), Defaults::schemaLists($typeDefaults));
            } else {
                $pageType = PageType::WebPage;
            }
        }

        // Paywalled content, when the edition has it.
        $paywall = $plugin->hasFeature(Feature::ExtendedSchema) ? $plugin->getDefaults()->paywall($element) : null;

        return new SchemaSettings($plugin->getIdentity()->forSite($site), $pageType, $custom, $entity, $paywall);
    }

    /** Trace label of an entry type's defaults layer. */
    public static function entryTypeLayerName(EntryType $entryType): string
    {
        return "Entry type defaults: {$entryType->name}";
    }

    /** Trace label of a category group's defaults layer. */
    public static function categoryGroupLayerName(CategoryGroup $group): string
    {
        return "Category group defaults: {$group->name}";
    }

    /**
     * Adds a defaults layer. An invalid template skips that layer (logged)
     * instead of breaking every page that uses it; the settings UI validates
     * templates before saving, so this only happens with hand-edited config.
     *
     * @param list<Layer> $layers
     * @param array<string, mixed> $config
     */
    private function addTemplateLayer(array &$layers, string $name, array $config): void
    {
        if ($config === []) {
            return;
        }

        try {
            $layers[] = TemplateLayer::fromConfig($name, Defaults::layerConfig($config), $this->tokenEngine ??= new SafeTokenEngine());
        } catch (TemplateSyntaxError $e) {
            Craft::warning("Skipping \"{$name}\": {$e->getMessage()} in \"{$e->template}\"", __METHOD__);
        }
    }
}
