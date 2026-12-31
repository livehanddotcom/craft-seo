<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use LiveHand\Seo\Feature;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use LiveHand\Seo\Engine\Crawl\RobotsHeaderRules;
use LiveHand\Seo\Engine\Resolve\Layer;
use LiveHand\Seo\Engine\Resolve\LayeredResolver;
use LiveHand\Seo\Engine\Resolve\Layers\OverridesLayer;
use LiveHand\Seo\Engine\Resolve\Layers\RobotsRulesLayer;
use LiveHand\Seo\Engine\Resolve\Layers\StructuredDataLayer;
use LiveHand\Seo\Engine\Resolve\Layers\SubjectLayer;
use LiveHand\Seo\Engine\Resolve\Layers\TemplateLayer;
use LiveHand\Seo\Engine\Schema\EntityTemplate;
use LiveHand\Seo\Engine\Schema\Identity;
use LiveHand\Seo\Engine\Schema\JsonLdError;
use LiveHand\Seo\Engine\Schema\JsonLdTemplate;
use LiveHand\Seo\Engine\Schema\PageType;
use LiveHand\Seo\Engine\Schema\SchemaSettings;
use LiveHand\Seo\Engine\Site\SiteContext;
use LiveHand\Seo\Engine\Sitemap\SitemapPolicy;
use LiveHand\Seo\Engine\Subject\Overrides;
use LiveHand\Seo\Engine\Template\SafeTokenEngine;
use LiveHand\Seo\Engine\Template\TemplateSyntaxError;
use LiveHand\Seo\Plugin;
use CraftCms\Cms\Element\ElementHelper;
use LiveHand\Seo\Cp\FindingText;
use LiveHand\Seo\Engine\Checks\Finding;
use LiveHand\Seo\Engine\Document\Robots;
use LiveHand\Seo\Cp\Findings;
use LiveHand\Seo\Cp\Text;
use LiveHand\Seo\Engine\Document\SeoDocument;
use LiveHand\Seo\Engine\Schema\SchemaIssue;
use LiveHand\Seo\Engine\Schema\SchemaValidator;
use LiveHand\Seo\Engine\Resolve\DocumentField;
use LiveHand\Seo\Engine\Resolve\Resolution;
use LiveHand\Seo\Engine\Resolve\TraceEntry;

/**
 * Resolves pages with the current settings. Everything which is the same for all
 * pages of a site or entry type is worked out once, so keep an instance for one
 * batch of pages and no longer: the next batch may have other settings.
 */
final class Documents
{
    private const LAYER_SITE_DEFAULTS = 'Site defaults';
    /** The plugin setting that asks for large pictures in search results. */
    private const LAYER_LARGE_PREVIEWS = 'Large image previews';
    private ?SafeTokenEngine $tokenEngine = null;
    /** @var array<int,SiteContext> */
    private array $contexts = [];
    /** @var array<int,array{?Identity}> */
    private array $identities = [];
    /** @var array<string,array{site: list<Layer>, type: list<Layer>, image: DefaultImage, robots: list<Layer>, schema: ?SchemaSettings}> */
    private array $layers = [];
    /** @var array<int,array{0: list<Layer>, 1: list<Layer>}> For pages without an entry: what goes before the robots rules, and after */
    private array $pageLayers = [];
    private ?RobotsHeaderRules $robots = null;

    public function __construct(public readonly Defaults $defaults = new Defaults(), public readonly Lookups $lookups = new Lookups())
    {
    }

    public function page(Entry $entry): Page
    {
        return new Page($entry, lookups: $this->lookups);
    }

    public function resolve(Page $page): Resolution
    {
        $entry = $page->entry;
        $site = $entry->getSite();

        return Visitor::of($site, fn () => (new LayeredResolver($this->layers($entry, $entry->getType())))->resolve($page, $this->context($site)));
    }

    public function context(Site $site): SiteContext
    {
        return $this->contexts[$site->id] ??= $this->createContext($site);
    }

    private function createContext(Site $site): SiteContext
    {
        $chosen = Plugin::settings()->xDefaultSites[$this->lookups->group($site)] ?? '';
        // A disabled site has no pages to send anyone to.
        $target = $chosen && $chosen !== 'none' ? app(Sites::class)->getAllSites(false)->firstWhere('uid', $chosen) : null;
        $xDefault = $chosen !== 'none' && ($target && $target->groupId === $site->groupId
            ? $site->uid === $chosen : (bool)$site->primary);

        return new SiteContext((string)$site->id, $site->handle, $this->defaults->siteName($site),
            $site->getBaseUrl() ?? '', $site->language, (bool)$site->primary, isXDefault: $xDefault);
    }

    /**
     * Only a page's address and whether it may be indexed. No template, image or
     * structured data can change those, so this needs none of them.
     */
    public function indexing(Page $page): SeoDocument
    {
        $entry = $page->entry;
        $defaults = array_filter($this->defaults->typeDefaults($entry), is_bool(...))
            + array_filter($this->defaults->effectiveSiteDefaults($entry->getSite()), is_bool(...));

        return (new LayeredResolver([
            new SubjectLayer(),
            new TemplateLayer('Indexing', [], noindex: $defaults['noindex'] ?? null, nofollow: $defaults['nofollow'] ?? null),
            new OverridesLayer(),
            new RobotsRulesLayer($this->robots ??= Rules::robots()),
        ]))->resolve($page->facts(), $this->context($entry->getSite()))->document;
    }

    public function isIndexable(Page $page): bool
    {
        return SitemapPolicy::rowFor($this->indexing($page), $page->url()) !== null;
    }

    /** Whether the page is kept out of the sitemap, which says nothing about its tags. */
    public function isExcluded(Page $page): bool
    {
        return $page->overrides()->excludeFromSitemap ?? $this->defaults->excludesFromSitemap($page->entry);
    }

    /**
     * A page without an entry. A visit uses TemplatePages, which keeps the result.
     *
     * @param bool $hasRules Whether with the robots rules of its address
     */
    public function templatePage(Site $site, PageSubject $subject, bool $hasRules = false): Resolution
    {
        if (!isset($this->pageLayers[$site->id])) {
            $defaults = Defaults::layerConfig($this->defaults->effectiveSiteDefaults($site));
            $this->pageLayers[$site->id] = [
                [new SubjectLayer(), ...self::settingsLayers(), ...$this->templateLayer(self::LAYER_SITE_DEFAULTS, $defaults),
                    new OverridesLayer(), new DefaultImage($defaults[TemplateLayer::IMAGE_KEY])],
                self::hasStructuredData() ? [new StructuredDataLayer(new SchemaSettings($this->identity($site), PageType::WebPage, null))] : [],
            ];
        }
        [$layers, $schema] = $this->pageLayers[$site->id];
        $rules = $hasRules ? [new RobotsRulesLayer($this->robots ??= Rules::robots())] : [];

        return (new LayeredResolver([...$layers, ...$rules, ...$schema]))->resolve($subject, $this->context($site));
    }

    /**
     * A page without an entry which somebody has listed: its tags as they are in production,
     * and where each value comes from.
     *
     * @param ?string $heading Its main heading on this view, when it's known
     * @param bool $hasValues False for what they'd be without the values entered for it
     * @param bool $hasRules Whether with the robots rules of its address
     */
    public function resolvePage(Site $site, TemplatePage $page, ?string $heading = null, bool $hasValues = true, bool $hasRules = true): Resolution
    {
        $title = $page->label($heading);

        return $this->templatePage($site, new PageSubject($site, TemplatePages::url($site, $page->uri), $page->uri, $this->lookups, $title,
            $hasValues ? $page->overrides : new Overrides(),
            $this->lookups->sitePages((int)$site->id)->crumbs($page, $title, $site)), $hasRules);
    }

    /**
     * What the plugin settings say about every page. Below all defaults: those, the SEO field
     * and the robots header rules can say otherwise.
     *
     * @return list<Layer>
     */
    private static function settingsLayers(): array
    {
        return Plugin::settings()->largeImagePreviews
            ? [new TemplateLayer(self::LAYER_LARGE_PREVIEWS, [], new Robots(maxImagePreview: 'large'))] : [];
    }

    public static function templateUrl(Site $site, string $path): string
    {
        return rtrim((string)$site->getBaseUrl(), '/').'/'.ltrim($path, '/');
    }

    public static function hasStructuredData(): bool
    {
        return Feature::StructuredData->enabled() && Plugin::settings()->structuredDataEnabled;
    }

    public function identity(Site $site): ?Identity
    {
        return ($this->identities[$site->id] ??= [$this->findIdentity($site)])[0];
    }

    private function findIdentity(Site $site): ?Identity
    {
        $config = (array)app(ProjectConfig::class)->get('livehandSeo.identity.'.$this->lookups->group($site));
        $config['name'] = $config['displayName'] ?? null;

        return Identity::fromArray($config, isset($config['logo']) ? $this->lookups->logo((string)$config['logo'], $site) : null);
    }

    /**
     * @param bool $isDefaults Only the text and indexing the page would have without values of its own
     * @return list<Layer>
     */
    private function layers(Entry $element, EntryType $type, bool $isDefaults = false): array
    {
        $site = $element->getSite();
        $layers = $this->layers["$site->id:$type->uid"] ??= $this->compile($site, $element, $type);
        if ($isDefaults) {
            return [new SubjectLayer(), ...$layers['site'], ...$layers['type'], ...$layers['robots']];
        }
        $schema = $layers['schema'];
        // The only part which can differ between pages of one type: a switch on the page.
        $paywall = $schema && Feature::ExtendedSchema->enabled() ? $this->defaults->paywall($element) : null;
        if ($schema && $paywall) {
            $schema = new SchemaSettings($schema->identity, $schema->pageType, $schema->custom, $schema->entity, $paywall);
        }

        return [
            new SubjectLayer(),
            ...$layers['site'],
            ...$layers['type'],
            new OverridesLayer(),
            $layers['image'],
            // Per-path robots header rules win over the page's own settings.
            ...$layers['robots'],
            ...($schema ? [new StructuredDataLayer($schema)] : []),
        ];
    }

    private function compile(Site $site, Entry $element, EntryType $type): array
    {
        $siteDefaults = Defaults::layerConfig($this->defaults->effectiveSiteDefaults($site));
        // The type's defaults with what this site sets differently on top.
        $typeDefaults = $this->defaults->getEntryTypeDefaults($type->uid, $site->uid);
        $typeConfig = $typeDefaults === [] ? [] : Defaults::layerConfig($typeDefaults);
        $this->robots ??= Rules::robots();

        return [
            'site' => [...self::settingsLayers(), ...$this->templateLayer(self::LAYER_SITE_DEFAULTS, $siteDefaults)],
            'type' => $this->templateLayer(self::entryTypeLayerName($type), $typeConfig),
            'image' => new DefaultImage([...($typeConfig[TemplateLayer::IMAGE_KEY] ?? []), ...$siteDefaults[TemplateLayer::IMAGE_KEY]]),
            'robots' => $this->robots->rules !== [] ? [new RobotsRulesLayer($this->robots)] : [],
            'schema' => self::hasStructuredData() ? $this->schemaSettings($element, $type) : null,
        ];
    }

    private function schemaSettings(Entry $element, EntryType $type): SchemaSettings
    {
        $site = $element->getSite();
        $siteDefaults = $this->defaults->getSiteDefaults($site->uid);
        $typeDefaults = $this->defaults->typeDefaults($element);

        $pageType = PageType::tryFrom((string)($typeDefaults['schemaType'] ?? ''))
            ?? PageType::tryFrom((string)($siteDefaults['schemaType'] ?? ''))
            ?? PageType::WebPage;

        $custom = null;
        $json = $typeDefaults['jsonLd'] ?? null;
        if (is_string($json) && trim($json) !== '') {
            try {
                $custom = JsonLdTemplate::compile($json, $this->tokenEngine ??= new SafeTokenEngine());
            } catch (JsonLdError $e) {
                logger()->warning("Skipping custom JSON-LD for \"{$type->name}\": {$e->getMessage()}");
            }
        }

        $entity = Feature::ExtendedSchema->enabled() && $pageType->isEntity()
            ? EntityTemplate::compile($pageType, Defaults::schemaProperties($typeDefaults),
                $this->tokenEngine ??= new SafeTokenEngine(), Defaults::schemaLists($typeDefaults))
            : null;

        return new SchemaSettings($this->identity($site), $pageType, $custom, $entity);
    }

    public static function entryTypeLayerName(EntryType $entryType): string
    {
        return 'Entry type defaults: '.Text::name($entryType->name);
    }

    /**
     * DefaultImage takes care of the images.
     *
     * @return list<TemplateLayer>
     */
    private function templateLayer(string $name, array $config): array
    {
        unset($config[TemplateLayer::IMAGE_KEY]);
        if ($config === []) {
            return [];
        }

        try {
            return [TemplateLayer::fromConfig($name, $config, $this->tokenEngine ??= new SafeTokenEngine())];
        } catch (TemplateSyntaxError $e) {
            logger()->warning("Skipping \"{$name}\": {$e->getMessage()} in \"{$e->template}\"");
            return [];
        }
    }

    /** The title, description and indexing a page would have without values of its own. */
    public function defaults(Page $page): Resolution
    {
        $entry = $page->entry;
        $site = $entry->getSite();

        return Visitor::of($site, fn () => (new LayeredResolver($this->layers($entry, $entry->getType(), isDefaults: true)))
            ->resolve($page, $this->context($site)));
    }

    public function preview(Entry $element): array
    {
        $type = $element->getType();
        // It loads each field, block and image once, whoever asks.
        $page = $this->page($element);
        $site = $this->context($element->getSite());
        $full = $this->resolve($page);

        return $this->presentPreview($full, $this->defaults($page), $element->getSite(),
            [self::entryTypeLayerName($type) => 'livehand/seo/defaults/entry-types/' . $type->id], $this->defaults->excludesFromSitemap($element)) + [
            // New entries have a temporary slug until first saved; show the
            // site's address rather than "/blog/__temp_…".
            'url' => ElementHelper::isTempSlug($element->slug) ? ($site->baseUrl ?: null) : $element->getUrl(),
            'siteName' => $site->name,
            'findings' => Feature::LocalChecks->enabled() ? $this->presentFindings($full, $page) : [],
        ];
    }

    /** The same for a page without an entry, with the values somebody is entering for it. */
    public function previewPage(Site $site, TemplatePage $page): array
    {
        $full = $this->resolvePage($site, $page);

        return $this->presentPreview($full, $this->resolvePage($site, $page, hasValues: false), $site, [], $this->defaults->siteExcludesFromSitemap($site)) + [
            'url' => TemplatePages::url($site, $page->uri),
            'siteName' => $this->context($site)->name,
            'findings' => Feature::LocalChecks->enabled() ? array_map(
                static fn (Finding $finding): array => FindingText::present($finding->toArray()),
                app(Findings::class)->ofTemplatePage($page, $full),
            ) : [],
        ];
    }

    /**
     * @param Resolution $base What it would be without values of its own
     * @param array<string,string> $editUrls Where each layer is edited besides the site's defaults, for "Change this default" links
     */
    private function presentPreview(Resolution $full, Resolution $base, Site $site, array $editUrls, bool $isExcludedByDefault): array
    {
        $defaults = $base->document;
        $editUrls[self::LAYER_SITE_DEFAULTS] = 'livehand/seo/defaults/sites/' . $site->handle;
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

    private function presentFindings(Resolution $full, Page $page): array
    {
        $element = $page->entry;
        $altGaps = Visitor::of($element->getSite(), $page->altGaps(...));

        return array_map(
            static fn(Finding $finding): array => FindingText::present($finding->toArray()),
            app(Findings::class)->forPage($full, $element->getUrl(), $element->siteId, $element->getCanonicalId(), $altGaps,
                $this->defaults->emptyFields($element, $full->document)),
        );
    }

    /**
     * What a page's structured data contains, and what Google's rules say
     * about it. Null when structured data is turned off.
     *
     * @return array{types: list<string>, issues: list<array{type: string, path: string, severity: string, message: string}>, json: string}|null
     */
    public function schemaSummary(SeoDocument $document): ?array
    {
        if (!self::hasStructuredData()) {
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
            // Not the identity's: every page has it, and it's fixed in one place (Cp\Identity::gaps()).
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
}
