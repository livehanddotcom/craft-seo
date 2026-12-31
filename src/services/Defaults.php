<?php

namespace livehand\seo\services;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\events\ConfigEvent;
use craft\fields\Assets as AssetsField;
use craft\fields\Lightswitch;
use craft\fields\Matrix;
use craft\fields\Table;
use livehand\seo\helpers\FieldPath;
use livehand\seo\helpers\MappableFields;
use livehand\seo\helpers\Names;
use livehand\seo\helpers\Visitor;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\Site;
use craft\queue\Queue as CraftQueue;
use livehand\seo\helpers\Assets;
use livehand\seo\jobs\RefreshDocuments;
use livehand\seo\helpers\Sites;
use livehand\seo\Plugin;
use livehand\seo\engine\Document\TwitterCard;
use livehand\seo\engine\Document\Verification;
use livehand\seo\engine\Schema\EntityTemplate;
use livehand\seo\engine\Schema\JsonLdError;
use livehand\seo\engine\Schema\JsonLdTemplate;
use livehand\seo\engine\Schema\PageType;
use livehand\seo\engine\Schema\Paywall;
use livehand\seo\engine\Resolve\Layers\TemplateLayer;
use livehand\seo\engine\Resolve\ResolveContext;
use livehand\seo\engine\Template\SafeTokenEngine;
use livehand\seo\engine\Template\TemplateSyntaxError;
use livehand\seo\helpers\SiteContexts;
use livehand\seo\sources\CommerceProducts;
use livehand\seo\sources\PageGroup;
use livehand\seo\sources\PageSource;
use livehand\seo\sources\PageSources;
use livehand\seo\subjects\ElementSubject;
use Throwable;
use yii\base\Component;

/**
 * Site, entry-type, category group and page source group defaults, stored
 * in Project Config so they deploy with code. Everything is keyed by UID, so
 * renames never break it.
 *
 *   livehandSeo.defaults.sites.{siteUid}
 *   livehandSeo.defaults.entryTypes.{entryTypeUid}
 *   livehandSeo.defaults.categoryGroups.{groupUid}
 *   livehandSeo.defaults.{configKey}.{groupUid}   other plugins' groups (see PageSource):
 *                                                 productTypes (Commerce)
 *
 * Values use the engine's config keys (TemplateLayer::CONFIG_FIELDS plus
 * the FLAGS), and:
 *
 *   siteName      sites only: the site name in titles, social shares and
 *                 structured data, when it isn't the site's own name
 *   ogImage       the default social image, as an asset UID
 *   ogImageField  entry types, category groups and source groups: the handle of an assets
 *                 field whose first asset is the social image (ogImage when empty)
 *
 * Blank values are never stored: absent means "inherit".
 */
class Defaults extends Component
{
    public const CONFIG_KEY = 'livehandSeo.defaults';

    /**
     * Yes/no defaults. noindex and nofollow feed the engine;
     * excludeFromSitemap the sitemap; excludeFromMarkdown Markdown versions
     * and llms-full.txt.
     */
    public const FLAGS = ['noindex', 'nofollow', 'excludeFromSitemap', 'excludeFromMarkdown'];

    /**
     * Structured data defaults: schemaType (a PageType value, sites and
     * entry types), jsonLd (hand-written JSON-LD, entry types only),
     * paywall (PAYWALL_YES, PAYWALL_NO or PAYWALL_FIELD + a Lightswitch
     * field's handle) and paywallSections (class selectors).
     */
    public const SCHEMA_KEYS = ['schemaType', 'jsonLd', 'paywall', 'paywallSections'];

    /** Paywalled content: every page, none, or pages whose Lightswitch field is on. */
    public const PAYWALL_YES = 'yes';
    public const PAYWALL_NO = 'no';
    public const PAYWALL_FIELD = 'field:';

    /** Longest accepted list of paywalled section selectors, in characters. */
    public const PAYWALL_SECTIONS_MAX = 500;

    /**
     * The main entity's mapped properties, for entity content types
     * (Product, Event, …; not sites). Stored
     * nested, since project config keys can't hold dots:
     * ['offers' => ['price' => '{entry.price}']] for "offers.price".
     */
    public const SCHEMA_PROPERTIES = 'schemaProperties';

    /**
     * Lists built from a field's rows (an FAQ's questions), for entity
     * content types: [path => ['field' => handle, 'items' => nested item
     * paths => column]]. Stored nested like SCHEMA_PROPERTIES.
     */
    public const SCHEMA_LISTS = 'schemaLists';

    /** Longest accepted custom JSON-LD, in characters. */
    public const JSON_LD_MAX = 20000;

    /** Plain-text settings: the site name for titles, the image's asset UID and the image field's handle. */
    public const TEXT_KEYS = ['siteName', 'ogImage', 'ogImageField'];

    /** Site verification codes, by service (see Verification::SERVICES). Site defaults only. */
    public const VERIFICATION = TemplateLayer::VERIFICATION_KEY;

    /** Longest accepted site name for titles, in characters. */
    public const SITE_NAME_MAX = 100;

    /** Image references the engine passes to ElementSubject::image(). */
    public const IMAGE_REF_FIELD = 'field:';
    public const IMAGE_REF_ASSET = 'asset:';
    /** The page's own image from its page source (Shopify: the first product image). */
    public const IMAGE_REF_SOURCE = 'source:image';
    /** Set on a group's layer config when its source has images of its own; never stored. */
    public const SOURCE_IMAGE_KEY = 'sourceImage';

    /**
     * Where Craft stores this plugin's settings. Craft only matches handlers
     * at the exact path it writes, so listen here and compare the setting.
     */
    private const SETTINGS_PATH = 'plugins.livehand-seo.settings';

    /**
     * Where an entry type's (category group's, source group's) values for
     * one site live: siteOverrides.{siteUid}.{kind}.{uid}, apart from the
     * values for all sites so saving those never touches these.
     */
    public const SITE_OVERRIDES = 'siteOverrides';

    /**
     * What a site can set differently: the words, the social image and the
     * search visibility. Structured data stays the same on every site.
     */
    public const SITE_OVERRIDE_KEYS = [
        'title', 'description', 'ogTitle', 'ogDescription', 'ogType', 'twitterCard',
        'ogImage', 'ogImageField',
        'noindex', 'nofollow', 'excludeFromSitemap', 'excludeFromMarkdown',
    ];

    /** Config kinds with per-site values, besides page sources' (their configKey()). */
    public const KIND_ENTRY_TYPES = 'entryTypes';
    public const KIND_CATEGORY_GROUPS = 'categoryGroups';

    /**
     * Refresh jobs queued in this process and not started yet, with their
     * scope and job ID. A job clears its key when it starts
     * (markRefreshStarted), so a long-running worker or console command that
     * queues the same scope again after the first job ran still gets a new one.
     *
     * @var array<string, array{scope: array{elementType: class-string<ElementInterface>, siteId: ?int, entryTypeId: ?int, categoryGroupId: ?int, groupId: ?int}, jobIds: list<string|null>, pages: int}>
     */
    private array $queuedRefreshes = [];

    /**
     * How many pages the refreshes this request queued cover, for saying
     * so when defaults are saved.
     */
    public function queuedPages(): int
    {
        return array_sum(array_column($this->queuedRefreshes, 'pages'));
    }

    public function registerProjectConfigHandlers(): void
    {
        $projectConfig = Craft::$app->getProjectConfig();

        $projectConfig
            ->onAdd(self::CONFIG_KEY . '.sites.{uid}', [$this, 'handleChangedSiteDefaults'])
            ->onUpdate(self::CONFIG_KEY . '.sites.{uid}', [$this, 'handleChangedSiteDefaults'])
            ->onRemove(self::CONFIG_KEY . '.sites.{uid}', [$this, 'handleChangedSiteDefaults'])
            ->onAdd(self::CONFIG_KEY . '.entryTypes.{uid}', [$this, 'handleChangedEntryTypeDefaults'])
            ->onUpdate(self::CONFIG_KEY . '.entryTypes.{uid}', [$this, 'handleChangedEntryTypeDefaults'])
            ->onRemove(self::CONFIG_KEY . '.entryTypes.{uid}', [$this, 'handleChangedEntryTypeDefaults'])
            ->onAdd(self::CONFIG_KEY . '.categoryGroups.{uid}', [$this, 'handleChangedCategoryGroupDefaults'])
            ->onUpdate(self::CONFIG_KEY . '.categoryGroups.{uid}', [$this, 'handleChangedCategoryGroupDefaults'])
            ->onRemove(self::CONFIG_KEY . '.categoryGroups.{uid}', [$this, 'handleChangedCategoryGroupDefaults'])
            ->onAdd(self::CONFIG_KEY . '.' . self::SITE_OVERRIDES . '.{uid}.' . self::KIND_ENTRY_TYPES . '.{uid}', [$this, 'handleChangedSiteOverride'], self::KIND_ENTRY_TYPES)
            ->onUpdate(self::CONFIG_KEY . '.' . self::SITE_OVERRIDES . '.{uid}.' . self::KIND_ENTRY_TYPES . '.{uid}', [$this, 'handleChangedSiteOverride'], self::KIND_ENTRY_TYPES)
            ->onRemove(self::CONFIG_KEY . '.' . self::SITE_OVERRIDES . '.{uid}.' . self::KIND_ENTRY_TYPES . '.{uid}', [$this, 'handleChangedSiteOverride'], self::KIND_ENTRY_TYPES)
            ->onAdd(self::CONFIG_KEY . '.' . self::SITE_OVERRIDES . '.{uid}.' . self::KIND_CATEGORY_GROUPS . '.{uid}', [$this, 'handleChangedSiteOverride'], self::KIND_CATEGORY_GROUPS)
            ->onUpdate(self::CONFIG_KEY . '.' . self::SITE_OVERRIDES . '.{uid}.' . self::KIND_CATEGORY_GROUPS . '.{uid}', [$this, 'handleChangedSiteOverride'], self::KIND_CATEGORY_GROUPS)
            ->onRemove(self::CONFIG_KEY . '.' . self::SITE_OVERRIDES . '.{uid}.' . self::KIND_CATEGORY_GROUPS . '.{uid}', [$this, 'handleChangedSiteOverride'], self::KIND_CATEGORY_GROUPS)
            // After Craft's own handler (registered first), so the site is saved.
            ->onUpdate('sites.{uid}', [$this, 'handleChangedCraftSite'])
            ->onAdd(self::SETTINGS_PATH, [$this, 'handleChangedSettings'])
            ->onUpdate(self::SETTINGS_PATH, [$this, 'handleChangedSettings'])
            ->onRemove(self::SETTINGS_PATH, [$this, 'handleChangedSettings']);

        // Every source, installed or not: project config can bring defaults
        // for a plugin that's installed later in the same apply.
        foreach (PageSources::known() as $source) {
            $path = self::CONFIG_KEY . '.' . $source->configKey() . '.{uid}';
            $handler = fn(ConfigEvent $event) => $this->handleChangedGroupDefaults($source, $event);
            $projectConfig->onAdd($path, $handler)->onUpdate($path, $handler)->onRemove($path, $handler);
            $path = self::CONFIG_KEY . '.' . self::SITE_OVERRIDES . '.{uid}.' . $source->configKey() . '.{uid}';
            $projectConfig
                ->onAdd($path, [$this, 'handleChangedSiteOverride'], $source->configKey())
                ->onUpdate($path, [$this, 'handleChangedSiteOverride'], $source->configKey())
                ->onRemove($path, [$this, 'handleChangedSiteOverride'], $source->configKey());
        }
    }

    /**
     * What every site starts with, before anything is configured:
     * "Entry title – Site name" (just "Site name" when there's no title),
     * and the plain entry title for social shares.
     *
     * @return array<string, string>
     */
    public function builtInSiteDefaults(): array
    {
        // The separator is literal text inside a quoted template string.
        $separator = addcslashes(Plugin::getInstance()->getSettings()->titleSeparator, '"\\');

        return [
            'title' => '{entry.title|suffix(" ' . $separator . ' ")}{site.name}',
            'ogTitle' => '{entry.title}',
        ];
    }

    /**
     * Built-in defaults with the site's configured values on top.
     *
     * @return array<string, mixed>
     */
    public function effectiveSiteDefaults(Site $site): array
    {
        return array_merge($this->builtInSiteDefaults(), $this->getSiteDefaults($site->uid));
    }

    /** @return array<string, mixed> */
    public function getSiteDefaults(string $siteUid): array
    {
        return $this->read(".sites.{$siteUid}");
    }

    /** The site name in titles, social shares and structured data: the one set in its defaults, else the site's own. */
    public function siteName(Site $site): string
    {
        $name = $this->getSiteDefaults($site->uid)['siteName'] ?? null;

        return is_string($name) && trim($name) !== '' ? $name : $site->getName();
    }

    /** @param array<string, mixed> $defaults */
    public function saveSiteDefaults(string $siteUid, array $defaults): void
    {
        $this->write(".sites.{$siteUid}", $defaults, 'Update SEO defaults for a site');
    }

    /**
     * Copies site defaults to other sites: each key given takes the source
     * site's value, or is cleared where the source has none; the rest of
     * each site's defaults stay. Sites that wouldn't change aren't saved, so
     * their pages aren't refreshed. Refreshes are queued once per scope, so
     * copying to every site of a group refreshes the group once.
     *
     * @param list<string> $siteUids
     * @param list<string> $keys
     * @return list<string> UIDs of the sites that changed
     */
    public function copySiteDefaults(string $fromSiteUid, array $siteUids, array $keys): array
    {
        $source = $this->getSiteDefaults($fromSiteUid);
        $changed = [];
        foreach (array_unique($siteUids) as $siteUid) {
            if ($siteUid === $fromSiteUid) {
                continue;
            }
            $before = $this->getSiteDefaults($siteUid);
            $after = $before;
            foreach ($keys as $key) {
                if (array_key_exists($key, $source)) {
                    $after[$key] = $source[$key];
                } else {
                    unset($after[$key]);
                }
            }
            if (self::clean($after) == self::clean($before)) {
                continue;
            }
            $this->saveSiteDefaults($siteUid, $after);
            $changed[] = $siteUid;
        }

        return $changed;
    }

    /**
     * An entry type's defaults: for all sites, or as pages in $siteUid get
     * them (that site's own values on top).
     *
     * @return array<string, mixed>
     */
    public function getEntryTypeDefaults(string $entryTypeUid, ?string $siteUid = null): array
    {
        return $this->withSiteOverrides($this->read(".entryTypes.{$entryTypeUid}"), self::KIND_ENTRY_TYPES, $entryTypeUid, $siteUid);
    }

    /** @return array<string, mixed> */
    public function getCategoryGroupDefaults(string $groupUid, ?string $siteUid = null): array
    {
        return $this->withSiteOverrides($this->read(".categoryGroups.{$groupUid}"), self::KIND_CATEGORY_GROUPS, $groupUid, $siteUid);
    }

    /**
     * What one site sets differently for an entry type, category group or
     * source group ($kind: KIND_ENTRY_TYPES, KIND_CATEGORY_GROUPS or a
     * source's configKey()).
     *
     * @return array<string, mixed>
     */
    public function getSiteOverrides(string $siteUid, string $kind, string $uid): array
    {
        return $this->read('.' . self::SITE_OVERRIDES . ".{$siteUid}.{$kind}.{$uid}");
    }

    /** @param array<string, mixed> $values */
    public function saveSiteOverrides(string $siteUid, string $kind, string $uid, array $values): void
    {
        $values = array_intersect_key($values, array_flip(self::SITE_OVERRIDE_KEYS));
        $this->write('.' . self::SITE_OVERRIDES . ".{$siteUid}.{$kind}.{$uid}", $values, 'Update SEO defaults for one site');
    }

    /**
     * Every site's overrides: siteUid => kind => uid => values.
     *
     * @return array<string, array<string, array<string, array<string, mixed>>>>
     */
    public function allSiteOverrides(): array
    {
        $all = [];
        foreach ($this->read('.' . self::SITE_OVERRIDES) as $siteUid => $kinds) {
            foreach (is_array($kinds) ? $kinds : [] as $kind => $types) {
                foreach (is_array($types) ? $types : [] as $uid => $values) {
                    if (is_array($values) && $values !== []) {
                        $all[(string)$siteUid][(string)$kind][(string)$uid] = $values;
                    }
                }
            }
        }

        return $all;
    }

    /**
     * Sites (UIDs) that set something differently for a type.
     *
     * @return list<string>
     */
    public function sitesWithOverrides(string $kind, string $uid): array
    {
        $sites = [];
        foreach ($this->allSiteOverrides() as $siteUid => $kinds) {
            if (isset($kinds[$kind][$uid])) {
                $sites[] = $siteUid;
            }
        }

        return $sites;
    }

    /**
     * @param array<string, mixed> $shared
     * @return array<string, mixed>
     */
    private function withSiteOverrides(array $shared, string $kind, string $uid, ?string $siteUid): array
    {
        if ($siteUid === null) {
            return $shared;
        }
        $own = array_intersect_key($this->getSiteOverrides($siteUid, $kind, $uid), array_flip(self::SITE_OVERRIDE_KEYS));
        if ($own === []) {
            return $shared;
        }
        // An image of its own replaces the shared one and the shared field,
        // and the other way round, so a site's choice isn't hidden behind
        // the shared one (the field is tried before the image).
        if (isset($own['ogImage']) || isset($own['ogImageField'])) {
            unset($shared['ogImage'], $shared['ogImageField']);
        }

        return $own + $shared;
    }

    /** @param array<string, mixed> $defaults */
    public function saveCategoryGroupDefaults(string $groupUid, array $defaults): void
    {
        $this->write(".categoryGroups.{$groupUid}", $defaults, 'Update SEO defaults for a category group');
    }

    /**
     * A page source group's defaults: a Commerce product type's, ….
     *
     * @return array<string, mixed>
     */
    public function getGroupDefaults(PageSource $source, string $groupUid, ?string $siteUid = null): array
    {
        return $this->withSiteOverrides($this->read('.' . $source->configKey() . '.' . $groupUid), $source->configKey(), $groupUid, $siteUid);
    }

    /** @param array<string, mixed> $defaults */
    public function saveGroupDefaults(PageSource $source, string $groupUid, array $defaults): void
    {
        // The source's content type unless another is chosen (see Documents::schemaSettings()).
        $label = strtolower($source->groupLabel());
        $this->write('.' . $source->configKey() . '.' . $groupUid, $defaults, "Update SEO defaults for a {$label}", $source->defaultPageType());
    }

    /**
     * A group's defaults as its pages get them: what's stored, then the
     * source's default switches for those it leaves unset (Campaign:
     * noindex, left out of the sitemap).
     *
     * @return array<string, mixed>
     */
    public function groupDefaults(PageGroup $group, ?string $siteUid = null): array
    {
        return $this->getGroupDefaults($group->source, $group->uid, $siteUid) + $group->source->defaultFlags();
    }

    /** @return array<string, mixed> */
    public function getProductTypeDefaults(string $productTypeUid): array
    {
        return $this->getGroupDefaults(new CommerceProducts(), $productTypeUid);
    }

    /** @param array<string, mixed> $defaults */
    public function saveProductTypeDefaults(string $productTypeUid, array $defaults): void
    {
        $this->saveGroupDefaults(new CommerceProducts(), $productTypeUid, $defaults);
    }

    /**
     * The defaults an element gets on top of its site's: its entry type's,
     * category group's or page source group's (a Commerce product type's, …),
     * with what its site sets differently. Empty for other elements.
     *
     * @return array<string, mixed>
     */
    public function typeDefaults(Element $element): array
    {
        $siteUid = $element->getSite()->uid;
        if ($element instanceof Entry) {
            return $this->getEntryTypeDefaults($element->getType()->uid, $siteUid);
        }
        if ($element instanceof Category) {
            return $this->getCategoryGroupDefaults($element->getGroup()->uid, $siteUid);
        }
        $group = PageSources::groupOf($element);

        return $group !== null ? $this->groupDefaults($group, $siteUid) : [];
    }

    /**
     * The names of the fields that an element's description and picture come
     * from, when its defaults name one: for "Fill in “Summary”".
     *
     * @return array{description?: string, image?: string}
     */
    public function sourceFields(Element $element): array
    {
        $names = [];
        foreach (FieldPath::all($element->getFieldLayout()) as $path => [, $name]) {
            $names[$path] = $name;
        }
        $type = $this->typeDefaults($element);
        $fields = [];
        foreach ([$type, $this->effectiveSiteDefaults($element->getSite())] as $config) {
            foreach (self::fieldsIn($config['description'] ?? null) as $path) {
                if (isset($names[$path])) {
                    $fields['description'] = $names[$path];
                    break 2;
                }
            }
        }
        $image = $type['ogImageField'] ?? null;
        if (is_string($image) && isset($names[$image])) {
            $fields['image'] = $names[$image];
        }

        return $fields;
    }

    /**
     * What a template reads of the page itself, by path, in order:
     * "summary" for {entry.summary}.
     *
     * @return list<string>
     */
    private static function fieldsIn(mixed $template): array
    {
        if (!is_string($template) || $template === '') {
            return [];
        }
        try {
            $values = (self::$tokens ??= new SafeTokenEngine())->compile($template)->dependencies();
        } catch (TemplateSyntaxError) {
            return []; // hand-edited project config
        }

        return array_values(array_map(
            static fn(string $value): string => substr($value, (int)strpos($value, '.') + 1),
            array_filter($values, static fn(string $value): bool => str_contains($value, '.') && !str_starts_with($value, 'site.')),
        ));
    }

    /** Keeps the templates it has compiled. */
    private static ?SafeTokenEngine $tokens = null;

    /**
     * Stored defaults as the engine's TemplateLayer reads them: the image
     * settings become image references, the image field first.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function layerConfig(array $config): array
    {
        $refs = [];
        if (is_string($config['ogImageField'] ?? null) && $config['ogImageField'] !== '') {
            $refs[] = self::IMAGE_REF_FIELD . $config['ogImageField'];
        }
        if (($config[self::SOURCE_IMAGE_KEY] ?? false) === true) {
            $refs[] = self::IMAGE_REF_SOURCE;
        }
        if (is_string($config['ogImage'] ?? null) && $config['ogImage'] !== '') {
            $refs[] = self::IMAGE_REF_ASSET . $config['ogImage'];
        }
        unset($config['ogImageField'], $config['siteName'], $config[self::SOURCE_IMAGE_KEY]);
        $config[TemplateLayer::IMAGE_KEY] = $refs;

        return $config;
    }

    /**
     * The assets fields in a field layout, by path (see FieldPath): what an
     * image field default may name.
     *
     * @return array<string, string> field names keyed by path
     */
    public static function imageFields(?FieldLayout $layout): array
    {
        $fields = [];
        foreach (FieldPath::all($layout) as $path => [$field, $name]) {
            if ($field instanceof AssetsField) {
                $fields[$path] = $name;
            }
        }

        return $fields;
    }

    /**
     * A layout's Lightswitch fields, by path, for "paywalled when this is on".
     *
     * @return array<string, string> path => name
     */
    public static function lightswitchFields(?FieldLayout $layout): array
    {
        $fields = [];
        foreach (FieldPath::all($layout) as $path => [$field, $name]) {
            if ($field instanceof Lightswitch) {
                $fields[$path] = $name;
            }
        }

        return $fields;
    }

    /**
     * The element's paywalled content, from the entry type's (or group's)
     * setting, else the site's; null when it has none. Sections inherit
     * the same way, separately.
     */
    public function paywall(Element $element): ?Paywall
    {
        $type = $this->typeDefaults($element);
        $site = $this->getSiteDefaults($element->getSite()->uid);
        $mode = $type['paywall'] ?? $site['paywall'] ?? null;
        if (!is_string($mode) || $mode === self::PAYWALL_NO) {
            return null;
        }
        if ($mode !== self::PAYWALL_YES) {
            $path = str_starts_with($mode, self::PAYWALL_FIELD) ? substr($mode, strlen(self::PAYWALL_FIELD)) : '';
            [$owner, $field] = FieldPath::find($element, $path) ?? [null, null];
            if ($owner === null || !$field instanceof Lightswitch || $owner->getFieldValue((string)$field->handle) !== true) {
                return null;
            }
        }

        return Paywall::fromSelectors((string)($type['paywallSections'] ?? $site['paywallSections'] ?? ''));
    }

    /**
     * The defaults that decide which types of pages have no full text, by
     * path: no Markdown version, paywalls and indexing. What's stored of it is wrong,
     * not just out of date, when these change.
     *
     * @return array<string, bool|string>
     */
    public function fullTextRules(): array
    {
        $rules = [];
        $walk = static function(array $values, string $path) use (&$walk, &$rules): void {
            foreach ($values as $key => $value) {
                if (is_array($value)) {
                    $walk($value, "{$path}{$key}.");
                } elseif (in_array($key, ['excludeFromMarkdown', 'paywall', 'noindex'], true)) {
                    $rules[$path . $key] = $value;
                }
            }
        };
        $stored = Craft::$app->getProjectConfig()->get(self::CONFIG_KEY);
        $walk(is_array($stored) ? $stored : [], '');
        ksort($rules);

        return $rules;
    }

    /**
     * Whether the defaults leave this element out of Markdown versions (and
     * so llms-full.txt): the entry type's or category group's setting, else
     * the site's, else no.
     */
    public function excludesFromMarkdown(Element $element): bool
    {
        $value = $this->typeDefaults($element)['excludeFromMarkdown'] ?? null;
        if (is_bool($value)) {
            return $value;
        }

        return ($this->getSiteDefaults($element->getSite()->uid)['excludeFromMarkdown'] ?? false) === true;
    }

    /**
     * Whether the defaults leave this element out of the sitemap: the entry
     * type's or category group's setting, else the site's, else no.
     */
    public function excludesFromSitemap(Element $element): bool
    {
        $value = $this->typeDefaults($element)['excludeFromSitemap'] ?? null;

        return is_bool($value) ? $value : $this->siteExcludesFromSitemap($element->getSite());
    }

    /** The same for pages without an entry: only the site has a default for them. */
    public function siteExcludesFromSitemap(Site $site): bool
    {
        return ($this->getSiteDefaults($site->uid)['excludeFromSitemap'] ?? false) === true;
    }

    /** @param array<string, mixed> $defaults */
    public function saveEntryTypeDefaults(string $entryTypeUid, array $defaults): void
    {
        $this->write(".entryTypes.{$entryTypeUid}", $defaults, 'Update SEO defaults for an entry type');
    }

    /** Values offered for og:type. Anything else is rejected. */
    public const OG_TYPES = ['website', 'article', 'profile', 'book'];

    /**
     * Checks submitted defaults. Returns error messages keyed by config key;
     * empty when everything is valid.
     *
     * @param array<string, string|bool> $values output of clean()
     * @param FieldLayout|null $layout the entry type's, category group's or product type's, to check the image field against
     * @param PageType|null $defaultType the content type when none is chosen (see clean())
     * @return array<string, string>
     */
    public function validate(array $values, ?FieldLayout $layout = null, ?PageType $defaultType = null): array
    {
        $errors = [];
        $engine = new SafeTokenEngine();

        foreach (['title', 'description', 'ogTitle', 'ogDescription'] as $key) {
            $template = $values[$key] ?? null;
            if (!is_string($template)) {
                continue;
            }
            try {
                $engine->compile($template);
            } catch (TemplateSyntaxError $e) {
                $errors[$key] = Craft::t('livehand-seo', '{reason} (character {column})', [
                    'reason' => $e->reason,
                    'column' => $e->column(),
                ]);
            }
        }

        if (isset($values['ogType']) && !in_array($values['ogType'], self::OG_TYPES, true)) {
            $errors['ogType'] = Craft::t('livehand-seo', 'Choose one of the listed types.');
        }
        if (isset($values['twitterCard']) && !in_array($values['twitterCard'], TwitterCard::CARD_TYPES, true)) {
            $errors['twitterCard'] = Craft::t('livehand-seo', 'Choose one of the listed card types.');
        }
        $pageType = isset($values['schemaType']) ? PageType::tryFrom((string)$values['schemaType']) : null;
        if (isset($values['schemaType']) && $pageType === null) {
            $errors['schemaType'] = Craft::t('livehand-seo', 'Choose one of the listed types.');
        }
        $pageType ??= isset($values['schemaType']) ? null : $defaultType;
        if ($pageType !== null && $pageType->isEntity()) {
            foreach (EntityTemplate::errors($pageType, self::schemaProperties($values), $engine) as $path => $message) {
                $errors[self::SCHEMA_PROPERTIES . '.' . $path] = Craft::t('livehand-seo', $message);
            }
            $lists = self::schemaLists($values);
            foreach (EntityTemplate::listErrors($pageType, $lists) as $path => $message) {
                $errors[self::SCHEMA_LISTS . '.' . $path] = Craft::t('livehand-seo', $message);
            }
            // Fields and columns the entry type has.
            if ($layout !== null) {
                $available = self::listFields($layout);
                foreach ($lists as $path => $list) {
                    if (isset($errors[self::SCHEMA_LISTS . '.' . $path])) {
                        continue;
                    }
                    if (!isset($available[$list['field']])) {
                        $errors[self::SCHEMA_LISTS . '.' . $path] = Craft::t('livehand-seo', 'Choose one of the listed fields.');
                        continue;
                    }
                    foreach ($list['items'] as $itemPath => $column) {
                        $key = self::SCHEMA_LISTS . ".{$path}.items.{$itemPath}";
                        if (!isset($errors[$key]) && !isset($available[$list['field']]['columns'][$column])) {
                            $errors[$key] = Craft::t('livehand-seo', 'Choose one of {field}’s columns.', ['field' => $available[$list['field']]['name']]);
                        }
                    }
                }
            }
        }
        if (isset($values['siteName'])) {
            $name = (string)$values['siteName'];
            if (mb_strlen($name) > self::SITE_NAME_MAX) {
                $errors['siteName'] = Craft::t('livehand-seo', 'Keep it under {max} characters.', ['max' => self::SITE_NAME_MAX]);
            } elseif (preg_match('/[\r\n]/', $name)) {
                $errors['siteName'] = Craft::t('livehand-seo', 'Use one line.');
            }
        }
        foreach ((array)($values[self::VERIFICATION] ?? []) as $service => $code) {
            if (!is_string($code) || Verification::code($code) === null) {
                $errors[self::VERIFICATION . '.' . $service] = Craft::t('livehand-seo', 'Paste the code, or the whole <meta> tag the service gives you.');
            }
        }
        if (isset($values['ogImage']) && !Assets::find((string)$values['ogImage']) instanceof Asset) {
            $errors['ogImage'] = Craft::t('livehand-seo', 'Choose an image.');
        }
        if (isset($values['ogImageField']) && !isset(self::imageFields($layout)[(string)$values['ogImageField']])) {
            $errors['ogImageField'] = Craft::t('livehand-seo', 'Choose one of the listed fields.');
        }
        if (isset($values['paywall'])) {
            $paywall = (string)$values['paywall'];
            $field = str_starts_with($paywall, self::PAYWALL_FIELD) ? substr($paywall, strlen(self::PAYWALL_FIELD)) : null;
            if (!in_array($paywall, [self::PAYWALL_YES, self::PAYWALL_NO], true) && ($field === null || !isset(self::lightswitchFields($layout)[$field]))) {
                $errors['paywall'] = Craft::t('livehand-seo', 'Choose one of the listed options.');
            }
        }
        if (isset($values['paywallSections'])) {
            $sections = (string)$values['paywallSections'];
            $invalid = Paywall::invalid($sections);
            if (mb_strlen($sections) > self::PAYWALL_SECTIONS_MAX) {
                $errors['paywallSections'] = Craft::t('livehand-seo', 'Keep it under {max} characters.', ['max' => self::PAYWALL_SECTIONS_MAX]);
            } elseif ($invalid !== []) {
                $errors['paywallSections'] = Craft::t('livehand-seo', 'Google only accepts class names, like .premium. Not: {list}', ['list' => implode(' ', $invalid)]);
            }
        }
        if (isset($values['jsonLd'])) {
            $json = (string)$values['jsonLd'];
            if (mb_strlen($json) > self::JSON_LD_MAX) {
                $errors['jsonLd'] = Craft::t('livehand-seo', 'Keep it under {max} characters.', ['max' => self::JSON_LD_MAX]);
            } else {
                try {
                    JsonLdTemplate::compile($json, $engine);
                } catch (JsonLdError $e) {
                    $errors['jsonLd'] = $e->getMessage();
                }
            }
        }

        return $errors;
    }

    /**
     * Renders each template against a real element, so the defaults screen
     * can show "Example: …" under every field. Invalid templates are skipped.
     *
     * @param array<string, mixed> $templates
     * @return array<string, string> rendered text keyed by config key
     */
    public function examples(array $templates, ?Element $element): array
    {
        if ($element === null) {
            return [];
        }

        return Visitor::of($element->getSite(), static function() use ($templates, $element): array {
            $engine = new SafeTokenEngine();
            $context = new ResolveContext(new ElementSubject($element), SiteContexts::fromSite($element->getSite()));
            $examples = [];

            foreach (['title', 'description', 'ogTitle', 'ogDescription'] as $key) {
                $template = $templates[$key] ?? null;
                if (!is_string($template) || trim($template) === '') {
                    continue;
                }
                try {
                    $examples[$key] = $engine->compile($template)->render($context);
                } catch (TemplateSyntaxError) {
                    // shown as a validation error instead
                }
            }

            return $examples;
        });
    }

    /**
     * Keeps only known keys with real values: trimmed non-empty strings for
     * templates, booleans for robots flags.
     *
     * @param array<array-key, mixed> $values
     * @param PageType|null $defaultType the content type when none is chosen
     *     (the page source's, e.g. Product for Commerce product types)
     * @return array<string, mixed>
     */
    public static function clean(array $values, ?PageType $defaultType = null): array
    {
        $clean = [];
        foreach (array_keys(TemplateLayer::CONFIG_FIELDS) as $key) {
            $value = $values[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $clean[$key] = trim($value);
            }
        }
        foreach (self::FLAGS as $key) {
            if (is_bool($values[$key] ?? null)) {
                $clean[$key] = $values[$key];
            }
        }
        foreach (self::SCHEMA_KEYS as $key) {
            $value = $values[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $clean[$key] = trim(str_replace(["\r\n", "\r"], "\n", $value));
            }
        }
        foreach (self::TEXT_KEYS as $key) {
            $value = $values[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $clean[$key] = trim($value);
            }
        }
        // Site verification codes: the code from a pasted <meta> tag, or
        // what was typed (validate() says when it isn't a code).
        $codes = [];
        $posted = is_array($values[self::VERIFICATION] ?? null) ? $values[self::VERIFICATION] : [];
        foreach (array_keys(Verification::SERVICES) as $service) {
            $value = $posted[$service] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $codes[$service] = Verification::code($value) ?? trim($value);
            }
        }
        if ($codes !== []) {
            $clean[self::VERIFICATION] = $codes;
        }

        // Mapped properties, for the chosen entity type only. The defaults
        // screen posts them per type ([type][path]); stored config is nested.
        $type = isset($clean['schemaType']) ? PageType::tryFrom($clean['schemaType']) : $defaultType;
        $posted = is_array($values[self::SCHEMA_PROPERTIES] ?? null) ? $values[self::SCHEMA_PROPERTIES] : [];
        if ($type !== null && $type->isEntity()) {
            $flat = self::isPerType($posted) ? (is_array($posted[$type->value] ?? null) ? $posted[$type->value] : []) : self::flatten($posted);
            $properties = EntityTemplate::clean($type, array_map(
                static fn (mixed $v): mixed => is_string($v) ? str_replace(["\r\n", "\r"], "\n", $v) : $v,
                $flat,
            ));
            if ($properties !== []) {
                $clean[self::SCHEMA_PROPERTIES] = self::nest($properties);
            }
            $postedLists = is_array($values[self::SCHEMA_LISTS] ?? null) ? $values[self::SCHEMA_LISTS] : [];
            $lists = [];
            $postedLists = self::isPerType($postedLists) ? (is_array($postedLists[$type->value] ?? null) ? $postedLists[$type->value] : []) : $postedLists;
            foreach (EntityTemplate::cleanLists($type, self::listsInput($postedLists)) as $path => $list) {
                $lists[$path] = ['field' => $list['field'], 'items' => self::nest($list['items'])];
            }
            if ($lists !== []) {
                $clean[self::SCHEMA_LISTS] = $lists;
            }
        }

        return $clean;
    }

    /**
     * Whether posted properties or lists are keyed by content type, as the
     * defaults screen posts them ([type][path]), rather than by path. A type
     * with nothing posted (an FAQ page has no properties) then gets nothing,
     * not every other type's.
     *
     * @param array<array-key, mixed> $posted
     */
    private static function isPerType(array $posted): bool
    {
        foreach (array_keys($posted) as $key) {
            if (is_string($key) && PageType::tryFrom($key) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Stored lists, their item paths flat: ['mainEntity' => ['field' => 'faqs',
     * 'items' => ['acceptedAnswer.text' => 'answer']]].
     *
     * @param array<array-key, mixed> $values defaults, as stored or cleaned
     * @return array<string, array{field: string, items: array<string, string>}>
     */
    public static function schemaLists(array $values): array
    {
        $stored = $values[self::SCHEMA_LISTS] ?? null;
        $lists = [];
        foreach (self::listsInput(is_array($stored) ? $stored : []) as $path => $list) {
            if (is_string($path) && is_string($list['field'] ?? null)) {
                $items = [];
                foreach (is_array($list['items'] ?? null) ? self::flatten($list['items']) : [] as $itemPath => $column) {
                    if (is_string($column)) {
                        $items[$itemPath] = $column;
                    }
                }
                $lists[$path] = ['field' => $list['field'], 'items' => $items];
            }
        }

        return $lists;
    }

    /**
     * Lists as posted or stored, items flat (the form posts item paths with dots).
     *
     * @param array<array-key, mixed> $lists
     * @return array<array-key, mixed>
     */
    private static function listsInput(array $lists): array
    {
        foreach ($lists as $path => $list) {
            if (is_array($list) && is_array($list['items'] ?? null)) {
                $lists[$path]['items'] = self::flatten($list['items']);
            }
        }

        return $lists;
    }

    /**
     * What a layout's list fields offer: Matrix and Neo fields (their block
     * types' fields, and "title"), and tables (their columns), by path.
     *
     * @return array<string, array{name: string, columns: array<string, string>}>
     */
    public static function listFields(?FieldLayout $layout): array
    {
        $fields = [];
        foreach (FieldPath::all($layout) as $path => [$field, $name]) {
            $columns = [];
            foreach ($field instanceof Table ? $field->columns : [] as $column) {
                if (is_array($column) && is_string($column['handle'] ?? null) && $column['handle'] !== '') {
                    $columns[$column['handle']] = Names::heading($column) ?: $column['handle'];
                }
            }
            $types = match (true) {
                $field instanceof Matrix => $field->getEntryTypes(),
                $field instanceof \benf\neo\Field => $field->getBlockTypes(),
                default => [],
            };
            foreach ($types as $type) {
                if ($type instanceof EntryType && $type->hasTitleField) {
                    $columns['title'] = Craft::t('app', 'Title');
                }
                foreach (FieldPath::all($type->getFieldLayout()) as $column => [$subField, $columnName]) {
                    if (MappableFields::kinds($subField) !== []) {
                        $columns[$column] = $columnName;
                    }
                }
            }
            if ($columns !== []) {
                $fields[$path] = ['name' => $name, 'columns' => $columns];
            }
        }

        return $fields;
    }

    /**
     * Stored mapped properties, by path: ['offers.price' => '{entry.price}'].
     *
     * @param array<array-key, mixed> $values defaults, as stored or cleaned
     * @return array<string, string>
     */
    public static function schemaProperties(array $values): array
    {
        $stored = $values[self::SCHEMA_PROPERTIES] ?? null;
        $flat = [];
        foreach (is_array($stored) ? self::flatten($stored) : [] as $path => $value) {
            if (is_string($value)) {
                $flat[$path] = $value;
            }
        }

        return $flat;
    }

    /**
     * @param array<array-key, mixed> $nested
     * @return array<string, mixed>
     */
    private static function flatten(array $nested, string $prefix = ''): array
    {
        $flat = [];
        foreach ($nested as $key => $value) {
            $path = $prefix === '' ? (string)$key : "{$prefix}.{$key}";
            if (is_array($value)) {
                $flat += self::flatten($value, $path);
            } else {
                $flat[$path] = $value;
            }
        }

        return $flat;
    }

    /**
     * @param array<string, string> $flat
     * @return array<string, mixed>
     */
    private static function nest(array $flat): array
    {
        $nested = [];
        foreach ($flat as $path => $value) {
            $node = &$nested;
            foreach (explode('.', $path) as $key) {
                if (!is_array($node)) {
                    continue 2;
                }
                $node[$key] ??= [];
                $node = &$node[$key];
            }
            $node = $value;
            unset($node);
        }

        return $nested;
    }

    /**
     * Runs on add, update and remove, including when `project-config/apply`
     * brings changes from another environment. Re-resolves every page in
     * the site, one batched job per element type that has URLs.
     */
    public function handleChangedSiteDefaults(ConfigEvent $event): void
    {
        $site = Sites::byUid((string)($event->tokenMatches[0] ?? ''));
        if ($site !== null) {
            $this->refreshSite($site);
        }
    }

    public function handleChangedEntryTypeDefaults(ConfigEvent $event): void
    {
        $entryType = Craft::$app->getEntries()->getEntryTypeByUid((string)($event->tokenMatches[0] ?? ''));
        if ($entryType === null) {
            return; // the entry type itself was deleted; its entries go with it
        }

        $this->queueRefresh(['elementType' => Entry::class, 'entryTypeId' => $entryType->id]);
    }

    public function handleChangedCategoryGroupDefaults(ConfigEvent $event): void
    {
        $group = Craft::$app->getCategories()->getGroupByUid((string)($event->tokenMatches[0] ?? ''));
        if ($group === null) {
            return; // the group itself was deleted; its categories go with it
        }

        $this->queueRefresh(['elementType' => Category::class, 'categoryGroupId' => $group->id]);
    }

    public function handleChangedGroupDefaults(PageSource $source, ConfigEvent $event): void
    {
        // Applying project config can run before the source's plugin is
        // installed; its pages don't exist yet then.
        $group = $source->isActive() ? $source->groupByUid((string)($event->tokenMatches[0] ?? '')) : null;
        if ($group === null) {
            return;
        }

        $this->queueRefresh(['elementType' => $source->elementType(), 'groupId' => $group->id]);
    }

    /**
     * One site's values for a type changed: refresh that type's pages in
     * that site, or in its whole site group when indexing changed (the
     * other sites' hreflang links depend on it).
     */
    public function handleChangedSiteOverride(ConfigEvent $event): void
    {
        $site = Sites::byUid((string)($event->tokenMatches[0] ?? ''));
        $uid = (string)($event->tokenMatches[1] ?? '');
        $kind = is_string($event->data) ? $event->data : '';
        if ($site === null) {
            return;
        }
        $scope = self::typeScope($kind, $uid);
        if ($scope === null) {
            return;
        }
        $old = is_array($event->oldValue) ? $event->oldValue : [];
        $new = is_array($event->newValue) ? $event->newValue : [];
        $sites = ($old['noindex'] ?? null) !== ($new['noindex'] ?? null)
            ? Craft::$app->getSites()->getSitesByGroupId((int)$site->groupId, true)
            : [$site];
        foreach ($sites as $groupSite) {
            $this->queueRefresh($scope + ['siteId' => (int)$groupSite->id]);
        }
    }

    /**
     * The pages of an entry type, category group or source group, as a refresh scope.
     *
     * @return array{elementType: class-string<ElementInterface>, entryTypeId?: int, categoryGroupId?: int, groupId?: int}|null
     */
    private static function typeScope(string $kind, string $uid): ?array
    {
        return match ($kind) {
            self::KIND_ENTRY_TYPES => ($type = Craft::$app->getEntries()->getEntryTypeByUid($uid)) !== null
                ? ['elementType' => Entry::class, 'entryTypeId' => (int)$type->id] : null,
            self::KIND_CATEGORY_GROUPS => ($group = Craft::$app->getCategories()->getGroupByUid($uid)) !== null
                ? ['elementType' => Category::class, 'categoryGroupId' => (int)$group->id] : null,
            default => self::sourceScope($kind, $uid),
        };
    }

    /** @return array{elementType: class-string<ElementInterface>, groupId: int}|null */
    private static function sourceScope(string $configKey, string $uid): ?array
    {
        foreach (PageSources::known() as $source) {
            if ($source->configKey() === $configKey && $source->isActive()) {
                $group = $source->groupByUid($uid);

                return $group !== null ? ['elementType' => $source->elementType(), 'groupId' => (int)$group->id] : null;
            }
        }

        return null;
    }

    /**
     * Settings that change every page's output: the title separator (part
     * of the built-in title), whether structured data is output and whether
     * search engines are asked for large pictures.
     */
    public function handleChangedSettings(ConfigEvent $event): void
    {
        $changed = false;
        foreach (['titleSeparator', 'structuredDataEnabled', 'xDefaultSites', 'largeImagePreviews'] as $key) {
            $old = is_array($event->oldValue) ? ($event->oldValue[$key] ?? null) : null;
            $new = is_array($event->newValue) ? ($event->newValue[$key] ?? null) : null;
            $changed = $changed || $old != $new;
        }
        if (!$changed) {
            return;
        }
        foreach (Craft::$app->getSites()->getAllSites(true) as $site) {
            $this->refreshSite($site);
        }
    }

    /**
     * Refreshes the site and the other sites in its group: their hreflang
     * links depend on whether this site's versions are indexable.
     */
    private function refreshSite(Site $site): void
    {
        $this->refreshGroup((int)$site->groupId);
    }

    /**
     * A Craft site was changed (saved in the control panel, reordered, or
     * applied from project config). Refreshes only what shows the change:
     *
     * - its name: that site's own pages (website name, home crumb, titles);
     * - its URL, language, status, handle, primary flag or group: every
     *   site in its group (and the group it left), whose hreflang links
     *   point at it;
     * - only its place in the order: nothing (hreflang links are in site
     *   ID order, see ElementSubject::localizations()). Reordering sites
     *   saves every one of them.
     *
     * New sites aren't here: their pages are saved as Craft propagates them.
     * Nor are deleted ones (see handleDeletedCraftSite()), or an address
     * that changes without a change here (see SiteState).
     */
    public function handleChangedCraftSite(ConfigEvent $event): void
    {
        $old = is_array($event->oldValue) ? $event->oldValue : [];
        $new = is_array($event->newValue) ? $event->newValue : [];
        if ($old === [] || $new === []) {
            return;
        }
        // Craft stores flags as true or '1' (they can be environment
        // variables), and may switch between the two on the next save.
        $same = static fn(mixed $value): mixed => is_bool($value) ? ($value ? '1' : '0') : (is_int($value) ? (string)$value : $value);
        $changed = [];
        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $key) {
            if ($key !== 'sortOrder' && $same($old[$key] ?? null) !== $same($new[$key] ?? null)) {
                $changed[] = $key;
            }
        }
        if ($changed === []) {
            return;
        }
        // Never fail the site save over it.
        try {
            $sites = Craft::$app->getSites();
            $site = Sites::byUid((string)($event->tokenMatches[0] ?? ''));
            if ($site === null) {
                return;
            }
            if ($changed === ['name']) {
                $this->refreshOneSite((int)$site->id);

                return;
            }
            $this->refreshGroup((int)$site->groupId);
            $oldGroup = is_string($old['siteGroup'] ?? null) ? $sites->getGroupByUid($old['siteGroup']) : null;
            if ($oldGroup !== null && (int)$oldGroup->id !== (int)$site->groupId) {
                $this->refreshGroup((int)$oldGroup->id);
            }
        } catch (Throwable $e) {
            Craft::warning('Couldn’t queue the SEO tag refresh for a site change: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * A Craft site was deleted: the other sites in its group linked to its
     * pages (hreflang), and it may have been their x-default.
     */
    public function handleDeletedCraftSite(Site $site): void
    {
        // Never fail the deletion over it.
        try {
            $this->refreshGroup((int)$site->groupId);
        } catch (Throwable $e) {
            Craft::warning('Couldn’t queue the SEO tag refresh for a deleted site: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * A default image was replaced, edited or deleted: refreshes the pages
     * whose defaults (site, entry type, category group, a page source's
     * group) use it, in the background. Pages don't record a default image
     * as one of their own dependencies: on a large site that was a row per
     * page, and editing the image's alt text queued every page from the
     * editor's request.
     */
    public function handleAssetChanged(Asset $asset): void
    {
        // Stored as the asset's UID (see layerConfig()); "asset:{uid}" accepted too.
        $refs = [(string)$asset->uid, self::IMAGE_REF_ASSET . $asset->uid];
        $uses = static function(mixed $config) use ($refs): bool {
            $images = is_array($config) ? ($config[TemplateLayer::IMAGE_KEY] ?? null) : null;

            return array_intersect($refs, is_array($images) ? $images : [$images]) !== [];
        };
        $all = Craft::$app->getProjectConfig()->get(self::CONFIG_KEY);
        $all = is_array($all) ? $all : [];
        foreach ((array)($all['sites'] ?? []) as $uid => $config) {
            $site = $uses($config) ? Sites::byUid((string)$uid) : null;
            if ($site !== null) {
                $this->refreshOneSite((int)$site->id);
            }
        }
        foreach ((array)($all['entryTypes'] ?? []) as $uid => $config) {
            $entryType = $uses($config) ? Craft::$app->getEntries()->getEntryTypeByUid((string)$uid) : null;
            if ($entryType !== null) {
                $this->queueRefresh(['elementType' => Entry::class, 'entryTypeId' => $entryType->id]);
            }
        }
        foreach ((array)($all['categoryGroups'] ?? []) as $uid => $config) {
            $group = $uses($config) ? Craft::$app->getCategories()->getGroupByUid((string)$uid) : null;
            if ($group !== null) {
                $this->queueRefresh(['elementType' => Category::class, 'categoryGroupId' => $group->id]);
            }
        }
        foreach (PageSources::active() as $source) {
            foreach ((array)($all[$source->configKey()] ?? []) as $uid => $config) {
                $group = $uses($config) ? $source->groupByUid((string)$uid) : null;
                if ($group !== null) {
                    $this->queueRefresh(['elementType' => $source->elementType(), 'groupId' => $group->id]);
                }
            }
        }
        // One site's own image for a type: that type's pages in that site.
        foreach ((array)($all[self::SITE_OVERRIDES] ?? []) as $siteUid => $kinds) {
            $site = Sites::byUid((string)$siteUid);
            foreach ($site !== null ? (array)$kinds : [] as $kind => $types) {
                foreach ((array)$types as $uid => $config) {
                    $scope = $uses($config) ? self::typeScope((string)$kind, (string)$uid) : null;
                    if ($scope !== null) {
                        $this->queueRefresh($scope + ['siteId' => (int)$site->id]);
                    }
                }
            }
        }
    }

    /** Re-resolves every page in one site. */
    public function refreshOneSite(int $siteId): void
    {
        foreach (Craft::$app->getElements()->getAllElementTypes() as $elementType) {
            /** @var class-string<ElementInterface> $elementType */
            if ($elementType::hasUris()) {
                $this->queueRefresh(['elementType' => $elementType, 'siteId' => $siteId]);
            }
        }
    }

    /** Re-resolves every page in every site of a site group. */
    public function refreshGroup(int $groupId): void
    {
        $sites = Craft::$app->getSites();
        $groupSites = $sites->getSitesByGroupId($groupId, true);
        // One group with every site (the usual setup): one job per element type.
        $siteIds = count($groupSites) === count($sites->getAllSites(true))
            ? [null]
            : array_map(static fn(Site $site): int => (int)$site->id, $groupSites);

        foreach ($siteIds as $siteId) {
            foreach (Craft::$app->getElements()->getAllElementTypes() as $elementType) {
                /** @var class-string<ElementInterface> $elementType */
                if ($elementType::hasUris()) {
                    $this->queueRefresh(['elementType' => $elementType, 'siteId' => $siteId]);
                }
            }
        }
    }

    /**
     * Queues one RefreshDocuments job per scope per request. Craft can call
     * a handler more than once while applying project config.
     *
     * @param array{elementType: class-string<ElementInterface>, siteId?: int, entryTypeId?: int, categoryGroupId?: int, groupId?: int} $scope
     */
    private function queueRefresh(array $scope): void
    {
        Plugin::getInstance()->getDocuments()->forgetResolvers();

        $scope = [
            'elementType' => $scope['elementType'],
            'siteId' => $scope['siteId'] ?? null,
            'entryTypeId' => $scope['entryTypeId'] ?? null,
            'categoryGroupId' => $scope['categoryGroupId'] ?? null,
            'groupId' => $scope['groupId'] ?? null,
        ];
        // Saving defaults for a site and its entry types (an import does)
        // would otherwise refresh the same pages once per scope.
        foreach ($this->queuedRefreshes as $queued) {
            if (self::covers($queued['scope'], $scope)) {
                return;
            }
        }
        foreach ($this->queuedRefreshes as $key => $queued) {
            if (self::covers($scope, $queued['scope']) && self::cancel($queued['jobIds'])) {
                unset($this->queuedRefreshes[$key]);
            }
        }

        // One chain of jobs, or several parts for many pages (see RefreshDocuments::queue()).
        ['jobIds' => $jobIds, 'pages' => $pages] = RefreshDocuments::queue($scope);
        $key = self::refreshKey($scope['elementType'], $scope['siteId'], $scope['entryTypeId'], $scope['categoryGroupId'], $scope['groupId']);
        $this->queuedRefreshes[$key] = ['scope' => $scope, 'jobIds' => $jobIds, 'pages' => $pages];
    }

    /**
     * Whether refreshing scope $a refreshes every page scope $b would.
     *
     * @param array{elementType: string, siteId: ?int, entryTypeId: ?int, categoryGroupId: ?int, groupId: ?int} $a
     * @param array{elementType: string, siteId: ?int, entryTypeId: ?int, categoryGroupId: ?int, groupId: ?int} $b
     */
    private static function covers(array $a, array $b): bool
    {
        return $a['elementType'] === $b['elementType']
            && ($a['siteId'] === null || $a['siteId'] === $b['siteId'])
            && ($a['entryTypeId'] === null || $a['entryTypeId'] === $b['entryTypeId'])
            && ($a['categoryGroupId'] === null || $a['categoryGroupId'] === $b['categoryGroupId'])
            && ($a['groupId'] === null || $a['groupId'] === $b['groupId']);
    }

    /**
     * Takes a refresh's jobs off the queue if none has started. False when
     * it can't (or one may have started): then they all stay.
     *
     * @param list<string|null> $jobIds
     */
    private static function cancel(array $jobIds): bool
    {
        $queue = Craft::$app->getQueue();
        try {
            if (!$queue instanceof CraftQueue || $jobIds === [] || in_array(null, $jobIds, true)) {
                return false;
            }
            foreach ($jobIds as $jobId) {
                if (!$queue->isWaiting($jobId)) {
                    return false;
                }
            }
            foreach ($jobIds as $jobId) {
                $queue->release($jobId);
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** Called when a RefreshDocuments job starts; see $queuedRefreshes. */
    public function markRefreshStarted(string $elementType, ?int $siteId, ?int $entryTypeId, ?int $categoryGroupId = null, ?int $groupId = null): void
    {
        unset($this->queuedRefreshes[self::refreshKey($elementType, $siteId, $entryTypeId, $categoryGroupId, $groupId)]);
    }

    private static function refreshKey(string $elementType, ?int $siteId, ?int $entryTypeId, ?int $categoryGroupId, ?int $groupId): string
    {
        return "{$elementType}:{$siteId}:{$entryTypeId}:{$categoryGroupId}:{$groupId}";
    }

    /** @return array<string, mixed> */
    private function read(string $path): array
    {
        $value = Craft::$app->getProjectConfig()->get(self::CONFIG_KEY . $path);

        return is_array($value) ? $value : [];
    }

    /** @param array<string, mixed> $defaults */
    private function write(string $path, array $defaults, string $message, ?PageType $defaultType = null): void
    {
        $clean = self::clean($defaults, $defaultType);
        $projectConfig = Craft::$app->getProjectConfig();

        if ($clean === []) {
            $projectConfig->remove(self::CONFIG_KEY . $path, $message);
            // Removing the last one leaves an empty map (e.g. "categoryGroups: {}"),
            // which Craft would write out as an empty YAML file: remove it
            // too, and its parent when that's left empty (per-site values).
            for ($parent = substr($path, 0, (int)strrpos($path, '.')); $parent !== ''; $parent = substr($parent, 0, (int)strrpos($parent, '.'))) {
                if ($projectConfig->get(self::CONFIG_KEY . $parent) !== []) {
                    break;
                }
                $projectConfig->remove(self::CONFIG_KEY . $parent, $message);
            }
        } else {
            $projectConfig->set(self::CONFIG_KEY . $path, $clean, $message);
        }
    }
}
