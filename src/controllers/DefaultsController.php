<?php

namespace livehand\seo\controllers;

use Craft;
use livehand\seo\helpers\Input;
use craft\base\Element;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\models\CategoryGroup;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\Site;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use livehand\seo\engine\Schema\EntityList;
use livehand\seo\engine\Schema\EntityProperty;
use livehand\seo\engine\Schema\EntityTypes;
use livehand\seo\engine\Schema\PageType;
use livehand\seo\engine\Template\SafeTokenEngine;
use livehand\seo\engine\Template\TemplateSyntaxError;
use livehand\seo\Feature;
use livehand\seo\helpers\Assets;
use livehand\seo\helpers\ElementUrls;
use livehand\seo\helpers\MappableFields;
use livehand\seo\helpers\SiteMenu;
use livehand\seo\helpers\Sites;
use livehand\seo\Plugin;
use livehand\seo\services\Defaults;
use livehand\seo\sources\PageSource;
use livehand\seo\sources\PageSources;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * SEO defaults screens: one per site, entry type, category group and page
 * source group (with Craft Commerce, product type; see PageSource).
 *
 * Defaults live in Project Config, so they can only be changed where admin
 * changes are allowed (normally local development) and then deployed. On
 * other environments the screens are read-only.
 */
class DefaultsController extends Controller
{
    /** Pages from which the save message says the update takes a few minutes. */
    private const LARGE_REFRESH = 20000;

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Plugin::PERMISSION_DEFAULTS);

        return true;
    }

    public function actionIndex(): Response
    {
        $defaults = Plugin::getInstance()->getDefaults();
        // Those of blocks (a question in a list, say) have no pages for these to apply to.
        $withPages = Plugin::getInstance()->getSetup()->entryTypesWithPages();
        $entryTypes = array_filter(Craft::$app->getEntries()->getAllEntryTypes(), static fn(EntryType $type): bool => isset($withPages[(int)$type->id])
            || $defaults->getEntryTypeDefaults((string)$type->uid) !== []
            || $defaults->sitesWithOverrides(Defaults::KIND_ENTRY_TYPES, (string)$type->uid) !== []);
        usort($entryTypes, static fn(EntryType $a, EntryType $b): int => strcasecmp($a->name, $b->name));
        $categoryGroups = Craft::$app->getCategories()->getAllGroups();
        usort($categoryGroups, static fn(CategoryGroup $a, CategoryGroup $b): int => strcasecmp($a->name, $b->name));

        return $this->renderTemplate('livehand-seo/defaults/_index', [
            'sites' => Craft::$app->getSites()->getAllSites(),
            'entryTypes' => $entryTypes,
            'categoryGroups' => $categoryGroups,
            // Other plugins' groups (Commerce product types, …), those with any.
            'pageSources' => array_values(array_filter(
                array_map(static fn(PageSource $source): array => ['source' => $source, 'groups' => $source->groups()], PageSources::active()),
                static fn(array $item): bool => $item['groups'] !== [],
            )),
            'defaults' => $defaults,
            'readOnly' => !self::canEdit(),
            'canImportSeomatic' => Craft::$app->getUser()->getIsAdmin()
                && Plugin::getInstance()->hasFeature(Feature::Importers)
                && Plugin::getInstance()->getSeomaticImport()->hasData(),
            'canImportEther' => Craft::$app->getUser()->getIsAdmin()
                && Plugin::getInstance()->hasFeature(Feature::Importers)
                && Plugin::getInstance()->getEtherImport()->hasData(),
            'canImportSeomate' => Craft::$app->getUser()->getIsAdmin()
                && Plugin::getInstance()->hasFeature(Feature::Importers)
                && Plugin::getInstance()->getSeomateImport()->hasData(),
            'canTransfer' => Craft::$app->getUser()->getIsAdmin() && Plugin::getInstance()->hasFeature(Feature::SettingsTransfer),
        ]);
    }

    /**
     * @param array<string, mixed>|null $values posted values after a failed save
     * @param array<string, string>|null $errors
     */
    public function actionEditSite(string $siteHandle, ?array $values = null, ?array $errors = null): Response
    {
        $site = Craft::$app->getSites()->getSiteByHandle($siteHandle)
            ?? throw new NotFoundHttpException('Site not found');
        $defaults = Plugin::getInstance()->getDefaults();
        $values ??= $defaults->getSiteDefaults($site->uid);
        [$builtIn, $example] = self::exampleTarget('site', $site->uid);

        return $this->screen(
            title: Craft::t('livehand-seo', 'SEO defaults for {site}', ['site' => $site->getName()]),
            targetType: 'site',
            targetUid: $site->uid,
            values: $values,
            errors: $errors ?? [],
            inherited: $builtIn,
            inheritedLabel: Craft::t('livehand-seo', 'Leave blank to use the plugin’s default.'),
            example: $example,
            examples: $defaults->examples(array_merge($builtIn, $values), $example),
            siteName: $site->getName(),
        );
    }

    /**
     * @param array<string, mixed>|null $values posted values after a failed save
     * @param array<string, string>|null $errors
     */
    public function actionEditEntryType(int $entryTypeId, ?array $values = null, ?array $errors = null): Response
    {
        $entryType = Craft::$app->getEntries()->getEntryTypeById($entryTypeId)
            ?? throw new NotFoundHttpException('Entry type not found');
        $defaults = Plugin::getInstance()->getDefaults();
        $forSite = $this->forSite();
        $shared = $defaults->getEntryTypeDefaults($entryType->uid);
        $values ??= $forSite !== null ? $defaults->getSiteOverrides($forSite->uid, Defaults::KIND_ENTRY_TYPES, $entryType->uid) : $shared;
        [$inherited, $example] = self::exampleTarget('entryType', $entryType->uid, $forSite);
        $inherited = self::inheritedForSite($inherited, $shared, $forSite);

        return $this->screen(
            title: Craft::t('livehand-seo', 'SEO defaults for “{entryType}” entries', ['entryType' => $entryType->name]),
            targetType: 'entryType',
            targetUid: $entryType->uid,
            values: $values,
            errors: $errors ?? [],
            inherited: $inherited,
            inheritedLabel: self::inheritedLabel($forSite),
            example: $example,
            examples: $defaults->examples(array_merge($inherited, $values), $example),
            layout: $entryType->getFieldLayout(),
            forSite: $forSite,
            kind: Defaults::KIND_ENTRY_TYPES,
        );
    }

    /**
     * @param array<string, mixed>|null $values posted values after a failed save
     * @param array<string, string>|null $errors
     */
    public function actionEditCategoryGroup(int $groupId, ?array $values = null, ?array $errors = null): Response
    {
        $group = Craft::$app->getCategories()->getGroupById($groupId)
            ?? throw new NotFoundHttpException('Category group not found');
        $defaults = Plugin::getInstance()->getDefaults();
        $forSite = $this->forSite();
        $shared = $defaults->getCategoryGroupDefaults($group->uid);
        $values ??= $forSite !== null ? $defaults->getSiteOverrides($forSite->uid, Defaults::KIND_CATEGORY_GROUPS, $group->uid) : $shared;
        [$inherited, $example] = self::exampleTarget('categoryGroup', $group->uid, $forSite);
        $inherited = self::inheritedForSite($inherited, $shared, $forSite);

        return $this->screen(
            title: Craft::t('livehand-seo', 'SEO defaults for “{group}” categories', ['group' => $group->name]),
            targetType: 'categoryGroup',
            targetUid: $group->uid,
            values: $values,
            errors: $errors ?? [],
            inherited: $inherited,
            inheritedLabel: self::inheritedLabel($forSite),
            example: $example,
            examples: $defaults->examples(array_merge($inherited, $values), $example),
            layout: $group->getFieldLayout(),
            forSite: $forSite,
            kind: Defaults::KIND_CATEGORY_GROUPS,
        );
    }

    /**
     * A page source group's defaults: a Commerce product type's, …. Its
     * pages get the source's content type unless it says otherwise (Commerce
     * products are Products, with the price and stock from Commerce).
     *
     * @param array<string, mixed>|null $values posted values after a failed save
     * @param array<string, string>|null $errors
     */
    public function actionEditGroup(string $segment, int $groupId, ?array $values = null, ?array $errors = null): Response
    {
        $group = PageSources::bySegment($segment)?->groupById($groupId)
            ?? throw new NotFoundHttpException('Not found');
        $source = $group->source;
        $defaults = Plugin::getInstance()->getDefaults();
        $forSite = $this->forSite();
        $shared = $defaults->getGroupDefaults($source, $group->uid);
        $values ??= $forSite !== null ? $defaults->getSiteOverrides($forSite->uid, $source->configKey(), $group->uid) : $shared;
        [$inherited, $example] = self::exampleTarget($source->kind(), $group->uid, $forSite);
        $inherited = self::inheritedForSite($inherited, $shared, $forSite);

        return $this->screen(
            title: $source->screenTitle($group),
            targetType: $source->kind(),
            targetUid: $group->uid,
            values: $values,
            errors: $errors ?? [],
            inherited: $inherited,
            inheritedLabel: self::inheritedLabel($forSite),
            example: $example,
            examples: $defaults->examples(array_merge($inherited, $values), $example),
            layout: $source->fieldLayout($group),
            source: $source,
            forSite: $forSite,
            kind: $source->configKey(),
        );
    }

    /**
     * The site a type's screen is for (?forSite=handle), or null for the
     * values every site gets. Only offered when there are several sites.
     */
    private function forSite(): ?Site
    {
        $handle = $this->request->getQueryParam('forSite');
        if (!is_string($handle) || $handle === '' || count(Craft::$app->getSites()->getAllSites()) < 2) {
            return null;
        }

        return Craft::$app->getSites()->getSiteByHandle($handle) ?? throw new NotFoundHttpException('Site not found');
    }

    /**
     * What a type's screen inherits: the site's defaults, and for one
     * site, the type's values for every site on top.
     *
     * @param array<string, mixed> $inherited
     * @param array<string, mixed> $shared
     * @return array<string, mixed>
     */
    private static function inheritedForSite(array $inherited, array $shared, ?Site $forSite): array
    {
        return $forSite !== null ? array_merge($inherited, array_intersect_key($shared, array_flip(Defaults::SITE_OVERRIDE_KEYS))) : $inherited;
    }

    private static function inheritedLabel(?Site $forSite): string
    {
        return $forSite !== null
            ? Craft::t('livehand-seo', 'Leave blank to use the value for all sites.')
            : Craft::t('livehand-seo', 'Leave blank to use the site default.');
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        if (!self::canEdit()) {
            throw new ForbiddenHttpException('SEO defaults can only be changed where admin changes are allowed.');
        }

        $targetType = Input::text($this->request->getRequiredBodyParam('targetType'));
        $targetUid = Input::text($this->request->getRequiredBodyParam('targetUid'));
        $posted = $this->request->getBodyParam('defaults');
        $posted = self::normalizeImage(self::normalizeFlags(is_array($posted) ? $posted : []));
        // A page source's groups get its content type unless set otherwise (Commerce: Product).
        $source = PageSources::byKind($targetType);
        $defaultType = $source?->defaultPageType();
        $values = Defaults::clean($posted, $defaultType);

        $layout = null;
        $siteErrors = [];
        if ($targetType === 'site') {
            // Custom JSON-LD, image fields and products, events, … are set per entry type, category group or source group.
            unset($values['jsonLd'], $values['ogImageField'], $values[Defaults::SCHEMA_PROPERTIES], $values[Defaults::SCHEMA_LISTS]);
            if (PageType::tryFrom((string)($values['schemaType'] ?? ''))?->isEntity()) {
                $siteErrors['schemaType'] = Craft::t('livehand-seo', 'Set products, events, profiles and the other things a page can be about on their entry types.');
            }
        } else {
            unset($values['siteName'], $values[Defaults::VERIFICATION]); // site settings
            $layout = match ($targetType) {
                'entryType' => Craft::$app->getEntries()->getEntryTypeByUid($targetUid)?->getFieldLayout(),
                'categoryGroup' => Craft::$app->getCategories()->getGroupByUid($targetUid)?->getFieldLayout(),
                default => ($group = $source?->groupByUid($targetUid)) !== null ? $source->fieldLayout($group) : null,
            };
        }

        // One site's values for a type: only what can differ per site.
        $forSiteUid = Input::text($this->request->getBodyParam('forSiteUid'));
        $forSite = $forSiteUid !== '' && $targetType !== 'site' ? Sites::byUid($forSiteUid) : null;
        if ($forSiteUid !== '' && $targetType !== 'site' && $forSite === null) {
            throw new BadRequestHttpException('Unknown site');
        }
        if ($forSite !== null) {
            $values = array_intersect_key($values, array_flip(Defaults::SITE_OVERRIDE_KEYS));
        }

        $defaults = Plugin::getInstance()->getDefaults();
        $errors = $siteErrors + $defaults->validate($values, $layout, $defaultType);
        if ($errors !== []) {
            return $this->asFailure(
                Craft::t('livehand-seo', 'Couldn’t save the defaults.'),
                ['errors' => $errors],
                ['values' => $values, 'errors' => $errors],
            );
        }

        $kind = match ($targetType) {
            'entryType' => Defaults::KIND_ENTRY_TYPES,
            'categoryGroup' => Defaults::KIND_CATEGORY_GROUPS,
            default => $source?->configKey(),
        };
        if ($forSite !== null && $kind !== null && match ($targetType) {
            'entryType' => Craft::$app->getEntries()->getEntryTypeByUid($targetUid) !== null,
            'categoryGroup' => Craft::$app->getCategories()->getGroupByUid($targetUid) !== null,
            default => $source?->groupByUid($targetUid) !== null,
        }) {
            $defaults->saveSiteOverrides($forSite->uid, $kind, $targetUid, $values);
        } elseif ($forSite !== null) {
            throw new BadRequestHttpException('Unknown entry type, category group or source group');
        } elseif ($targetType === 'site' && Sites::byUid($targetUid) !== null) {
            $defaults->saveSiteDefaults($targetUid, $values);
        } elseif ($targetType === 'entryType' && Craft::$app->getEntries()->getEntryTypeByUid($targetUid) !== null) {
            $defaults->saveEntryTypeDefaults($targetUid, $values);
        } elseif ($targetType === 'categoryGroup' && Craft::$app->getCategories()->getGroupByUid($targetUid) !== null) {
            $defaults->saveCategoryGroupDefaults($targetUid, $values);
        } elseif ($source !== null && $source->groupByUid($targetUid) !== null) {
            $defaults->saveGroupDefaults($source, $targetUid, $values);
        } else {
            throw new BadRequestHttpException('Unknown site, entry type, category group or source group');
        }

        // Nobody waits for the update: pages keep their current tags until
        // theirs are done. On a large site, say it takes a while.
        $pages = $defaults->queuedPages();
        if ($pages >= self::LARGE_REFRESH) {
            return $this->asSuccess(Craft::t('livehand-seo', 'Defaults saved. {count, number} pages are being updated in the background, which takes a few minutes on a site this size. Until then, pages keep their current tags.', ['count' => $pages]));
        }

        return $this->asSuccess(Craft::t('livehand-seo', 'Defaults saved. Pages are being updated in the background.'));
    }

    /**
     * Copy a site's defaults to other sites: which settings, and which sites.
     */
    public function actionCopySite(string $siteHandle): Response
    {
        $plugin = Plugin::getInstance();
        if (!$plugin->hasFeature(Feature::CopySiteDefaults)) {
            throw new NotFoundHttpException();
        }
        $sites = Craft::$app->getSites();
        $site = $sites->getSiteByHandle($siteHandle) ?? throw new NotFoundHttpException('Site not found');
        $values = $plugin->getDefaults()->getSiteDefaults($site->uid);
        $image = is_string($values['ogImage'] ?? null) ? Assets::find($values['ogImage']) : null;
        $others = array_values(array_filter($sites->getAllSites(), static fn($s): bool => $s->id !== $site->id));
        $readOnly = !self::canEdit();

        $response = $this->asCpScreen()
            ->title(Craft::t('livehand-seo', 'Copy {site}’s defaults to other sites', ['site' => $site->getName()]))
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_DEFAULTS)
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->addCrumb(Craft::t('livehand-seo', 'SEO defaults'), 'livehand/seo/defaults')
            ->addCrumb($site->getName(), 'livehand/seo/defaults/sites/' . $site->handle)
            ->contentTemplate('livehand-seo/defaults/_copy', [
                'site' => $site,
                'values' => $values,
                'image' => $image,
                'others' => $others,
                'severalGroups' => count($sites->getAllGroups()) > 1,
                'readOnly' => $readOnly,
            ]);
        if ($readOnly) {
            return $response->noticeHtml(Craft::t('livehand-seo', 'Defaults are stored in project config. Change them where admin changes are allowed, then deploy.'));
        }
        if ($values === [] || $others === []) {
            return $response;
        }

        return $response
            ->action('livehand-seo/defaults/copy-site-defaults')
            ->submitButtonLabel(Craft::t('livehand-seo', 'Copy'))
            ->redirectUrl('livehand/seo/defaults');
    }

    public function actionCopySiteDefaults(): ?Response
    {
        $this->requirePostRequest();
        $plugin = Plugin::getInstance();
        if (!$plugin->hasFeature(Feature::CopySiteDefaults)) {
            throw new NotFoundHttpException();
        }
        if (!self::canEdit()) {
            throw new ForbiddenHttpException('SEO defaults can only be changed where admin changes are allowed.');
        }
        $sites = Craft::$app->getSites();
        $from = Sites::byUid(Input::text($this->request->getRequiredBodyParam('fromSiteUid')))
            ?? throw new BadRequestHttpException('Unknown site');
        $defaults = $plugin->getDefaults();
        $source = $defaults->getSiteDefaults($from->uid);

        $keys = $this->request->getBodyParam('keys');
        $keys = array_values(array_intersect(is_array($keys) ? array_map('strval', $keys) : [], array_keys($source)));
        $posted = $this->request->getBodyParam('sites');
        $targets = array_filter($sites->getAllSites(true), static fn($s): bool => $s->id !== $from->id
            && ($posted === '*' || (is_array($posted) && in_array((string)$s->id, array_map('strval', $posted), true))));
        $siteUids = array_values(array_map(static fn($s): string => $s->uid, $targets));

        if ($keys === [] || $siteUids === []) {
            return $this->asFailure(Craft::t('livehand-seo', 'Choose at least one setting and one site.'));
        }

        $changed = $defaults->copySiteDefaults($from->uid, $siteUids, $keys);
        if ($changed === []) {
            return $this->asSuccess(Craft::t('livehand-seo', 'Nothing to copy: those sites already have these settings.'));
        }
        $message = Craft::t('livehand-seo', 'Copied to {count, plural, =1{1 site} other{# sites}}. Pages are being updated in the background.', ['count' => count($changed)]);
        $pages = $defaults->queuedPages();
        if ($pages >= self::LARGE_REFRESH) {
            $message = Craft::t('livehand-seo', 'Copied to {count, plural, =1{1 site} other{# sites}}. {pages, number} pages are being updated in the background, which takes a few minutes on a site this size. Until then, pages keep their current tags.', ['count' => count($changed), 'pages' => $pages]);
        }

        return $this->asSuccess($message);
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, string> $errors
     * @param array<string, mixed> $inherited
     * @param array<string, string> $examples
     */
    /**
     * The defaults screen's tabs, each marked when one of its fields has an
     * error (the form opens on the first such tab).
     *
     * @param array<string, mixed> $errors
     * @return array<string, array{label: string, url: string, class?: string}>
     */
    private static function tabs(string $targetType, array $errors, bool $forSite = false): array
    {
        $tabs = [
            'lh-seo-tab-text' => Craft::t('livehand-seo', 'Titles and descriptions'),
            'lh-seo-tab-social' => Craft::t('livehand-seo', 'Social'),
            'lh-seo-tab-visibility' => Craft::t('livehand-seo', 'Search visibility'),
        ];
        // Structured data is the same on every site.
        if (!$forSite) {
            $tabs['lh-seo-tab-schema'] = Craft::t('livehand-seo', 'Structured data');
        }
        if ($targetType === 'site') {
            $tabs['lh-seo-tab-verification'] = Craft::t('livehand-seo', 'Verification');
        }
        $withErrors = [];
        foreach (array_keys($errors) as $key) {
            $key = (string)$key;
            $withErrors[match (true) {
                in_array($key, ['siteName', 'title', 'description'], true) => 'lh-seo-tab-text',
                in_array($key, ['ogTitle', 'ogDescription', 'ogImage', 'ogImageField', 'ogType', 'twitterCard'], true) => 'lh-seo-tab-social',
                in_array($key, ['noindex', 'nofollow', 'excludeFromSitemap', 'excludeFromMarkdown'], true) => 'lh-seo-tab-visibility',
                str_starts_with($key, 'verification') => 'lh-seo-tab-verification',
                default => 'lh-seo-tab-schema',
            }] = true;
        }
        $result = [];
        foreach ($tabs as $id => $label) {
            $result[$id] = ['label' => $label, 'url' => '#' . $id] + (isset($withErrors[$id]) ? ['class' => 'error'] : []);
        }

        return $result;
    }

    private function screen(
        string $title,
        string $targetType,
        string $targetUid,
        array $values,
        array $errors,
        array $inherited,
        string $inheritedLabel,
        ?Element $example,
        array $examples,
        ?string $siteName = null,
        ?FieldLayout $layout = null,
        ?PageSource $source = null,
        ?Site $forSite = null,
        ?string $kind = null,
    ): Response {
        $readOnly = !self::canEdit();
        $schema = $example !== null ? Plugin::getInstance()->getDocuments()->schemaSummaryFor($example) : null;
        $image = is_string($values['ogImage'] ?? null) ? Assets::find($values['ogImage']) : null;

        $crumbs = [
            ['label' => Plugin::getInstance()->productName(), 'url' => UrlHelper::cpUrl(Plugin::NAV_URL)],
            ['label' => Craft::t('livehand-seo', 'SEO defaults'), 'url' => UrlHelper::cpUrl('livehand/seo/defaults')],
        ];
        // A site's defaults: the site menu goes to another site's.
        $site = $targetType === 'site' ? Sites::byUid($targetUid) : null;
        $siteCrumb = $site !== null
            ? SiteMenu::crumb(Craft::$app->getSites()->getAllSites(), $site, ['path' => static fn(Site $s): string => 'livehand/seo/defaults/sites/' . $s->handle])
            : null;
        // A type's defaults: "All sites" or one site's own values.
        if ($targetType !== 'site') {
            $siteCrumb = SiteMenu::crumb(Craft::$app->getSites()->getAllSites(), $forSite, ['allSites' => true]);
        }
        if ($siteCrumb !== null) {
            array_unshift($crumbs, $siteCrumb);
        }

        $response = $this->asCpScreen()
            ->title($title)
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_DEFAULTS)
            ->crumbs($crumbs)
            ->tabs(self::tabs($targetType, $errors, $forSite !== null))
            ->contentTemplate('livehand-seo/defaults/_form', [
                'targetType' => $targetType,
                'targetUid' => $targetUid,
                'forSite' => $forSite,
                // Sites with their own values for this type, for the note on the screen for all sites.
                'overrideSites' => $forSite === null && $kind !== null
                    ? array_values(array_filter(array_map(
                        static fn(string $uid): ?Site => Sites::byUid($uid),
                        Plugin::getInstance()->getDefaults()->sitesWithOverrides($kind, $targetUid),
                    )))
                    : [],
                'values' => $values,
                'errors' => $errors,
                'inherited' => $inherited,
                'inheritedLabel' => $inheritedLabel,
                'example' => $example,
                'examples' => $examples,
                'siteName' => $siteName,
                'image' => $image,
                'imageFields' => Defaults::imageFields($layout),
                'switchFields' => Defaults::lightswitchFields($layout),
                'mappableFields' => $targetType !== 'site' ? MappableFields::forLayout($layout, $targetType, $source) : [],
                'listFields' => $targetType !== 'site' ? Defaults::listFields($layout) : [],
                'schemaLists' => Defaults::schemaLists($values),
                'paywallAvailable' => Plugin::getInstance()->hasFeature(Feature::ExtendedSchema),
                'schema' => $schema,
                'structuredDataEnabled' => Plugin::getInstance()->getSettings()->structuredDataEnabled,
                'entityTypes' => $targetType !== 'site' && Plugin::getInstance()->hasFeature(Feature::ExtendedSchema) ? self::entityTypes() : [],
                'schemaProperties' => Defaults::schemaProperties($values),
                // A source's groups get its content type unless set otherwise
                // (Commerce: Product), and it may fill some properties itself
                // (Commerce: the price and stock).
                'defaultEntity' => $source?->defaultPageType()?->value,
                'defaultEntityLabel' => $source?->defaultPageTypeLabel(),
                'sourceFilled' => $source?->filledProperties() ?? [],
                'sourceFilledNote' => $source?->filledNote(),
                'entryNote' => $source?->entryNote(),
                'sourceImageNote' => $source?->imageNote(),
                'jsonLdNote' => $source?->jsonLdNote(),
                // Switches the source turns on unless set here (Campaign: noindex).
                'sourceFlags' => $source?->defaultFlags() ?? [],
                'sourceFlagsNote' => $source?->defaultFlagsNote(),
                'readOnly' => $readOnly,
                'copyUrl' => $targetType === 'site' && Plugin::getInstance()->hasFeature(Feature::CopySiteDefaults) && count(Craft::$app->getSites()->getAllSites()) > 1
                    ? self::copyUrl($targetUid)
                    : null,
            ]);

        if ($readOnly) {
            return $response->noticeHtml(Craft::t('livehand-seo', 'Defaults are stored in project config. Change them where admin changes are allowed, then deploy.'));
        }

        return $response
            ->action('livehand-seo/defaults/save')
            ->redirectUrl('livehand/seo/defaults');
    }

    /**
     * The entity content types and their properties, for the form.
     *
     * @return list<array{type: string, label: string, properties: list<EntityProperty>, lists: list<EntityList>}>
     */
    private static function entityTypes(): array
    {
        $labels = [
            PageType::Product->value => Craft::t('livehand-seo', 'Product'),
            PageType::Event->value => Craft::t('livehand-seo', 'Event'),
            PageType::Recipe->value => Craft::t('livehand-seo', 'Recipe'),
            PageType::JobPosting->value => Craft::t('livehand-seo', 'Job posting'),
            PageType::VideoObject->value => Craft::t('livehand-seo', 'Video'),
            PageType::SoftwareApplication->value => Craft::t('livehand-seo', 'Software app'),
            PageType::Course->value => Craft::t('livehand-seo', 'Course'),
            PageType::Dataset->value => Craft::t('livehand-seo', 'Dataset'),
            PageType::Service->value => Craft::t('livehand-seo', 'Service'),
            PageType::ProfilePage->value => Craft::t('livehand-seo', 'Profile page (a person)'),
            PageType::FAQPage->value => Craft::t('livehand-seo', 'FAQ page'),
        ];
        $types = [];
        foreach (PageType::cases() as $type) {
            if ($type->isEntity()) {
                $types[] = ['type' => $type->value, 'label' => $labels[$type->value] ?? $type->value, 'properties' => EntityTypes::properties($type), 'lists' => EntityTypes::lists($type)];
            }
        }

        return $types;
    }

    /**
     * Yes/no selects post '' (inherit), '1' or '0'.
     *
     * @param array<array-key, mixed> $posted
     * @return array<array-key, mixed>
     */
    private static function normalizeFlags(array $posted): array
    {
        foreach (Defaults::FLAGS as $flag) {
            $posted[$flag] = match ($posted[$flag] ?? '') {
                '1' => true,
                '0' => false,
                default => null,
            };
        }

        return $posted;
    }

    /**
     * The image picker posts a list of asset IDs (or '' when cleared); the
     * defaults store the asset's UID, which holds up across environments.
     *
     * @param array<array-key, mixed> $posted
     * @return array<array-key, mixed>
     */
    private static function normalizeImage(array $posted): array
    {
        $ids = $posted['ogImage'] ?? null;
        $id = is_array($ids) ? reset($ids) : $ids;
        $asset = is_scalar($id) && ctype_digit((string)$id) ? Assets::find((int)$id) : null;
        // An ID that isn't an asset stays, so validation reports it.
        $posted['ogImage'] = $asset instanceof Asset ? $asset->uid : (is_scalar($id) && (string)$id !== '' ? (string)$id : null);

        return $posted;
    }

    private static function copyUrl(string $siteUid): ?string
    {
        $site = Sites::byUid($siteUid);

        return $site !== null ? 'livehand/seo/defaults/sites/' . $site->handle . '/copy' : null;
    }

    /**
     * The examples for templates as typed, before saving: the defaults
     * screen asks for them as the person types.
     */
    public function actionPreview(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        // Where defaults can't be saved, there's nothing to preview.
        if (!self::canEdit()) {
            throw new ForbiddenHttpException('Defaults can’t be changed here.');
        }
        $targetType = Input::text($this->request->getRequiredBodyParam('targetType'));
        $targetUid = Input::text($this->request->getRequiredBodyParam('targetUid'));
        $posted = $this->request->getBodyParam('defaults');
        $posted = is_array($posted) ? $posted : [];
        // The example the screen showed, looked up by its ID rather than
        // searched for again on every keystroke.
        $inherited = self::inheritedFor($targetType, $targetUid, Input::text($this->request->getBodyParam('forSiteUid')));
        $example = self::viewableExample(
            Craft::$app->getElements()->getElementById(
                (int)$this->request->getBodyParam('exampleId'),
                null,
                (int)$this->request->getBodyParam('exampleSiteId') ?: null,
                ['status' => null],
            ),
        );

        // Blank inherits, as when saved. A template that doesn't compile yet
        // (half typed) is reported, so the screen keeps its last example.
        $values = [];
        $invalid = [];
        $engine = new SafeTokenEngine();
        foreach (['title', 'description', 'ogTitle', 'ogDescription'] as $key) {
            if (is_string($posted[$key] ?? null) && trim($posted[$key]) !== '') {
                $values[$key] = trim($posted[$key]);
                try {
                    $engine->compile($values[$key]);
                } catch (TemplateSyntaxError) {
                    $invalid[] = $key;
                }
            }
        }

        return $this->asJson([
            'examples' => $example !== null ? Plugin::getInstance()->getDefaults()->examples(array_merge($inherited, $values), $example) : [],
            'invalid' => $invalid,
        ]);
    }

    /** The example, if the person may see it: its fields are shown. */
    public static function viewableExample(mixed $element): ?Element
    {
        $user = Craft::$app->getUser()->getIdentity();

        return $element instanceof Element && $user !== null && Craft::$app->getElements()->canView($element, $user)
            ? $element
            : null;
    }

    /**
     * What a defaults screen inherits.
     *
     * @return array<string, mixed>
     */
    private static function inheritedFor(string $targetType, string $targetUid, string $forSiteUid = ''): array
    {
        $defaults = Plugin::getInstance()->getDefaults();
        if ($targetType === 'site') {
            Sites::byUid($targetUid) ?? throw new NotFoundHttpException('Site not found');

            return $defaults->builtInSiteDefaults();
        }
        if ($targetType === 'entryType') {
            Craft::$app->getEntries()->getEntryTypeByUid($targetUid) ?? throw new NotFoundHttpException('Entry type not found');
        } elseif ($targetType === 'categoryGroup') {
            Craft::$app->getCategories()->getGroupByUid($targetUid) ?? throw new NotFoundHttpException('Category group not found');
        } else {
            $source = PageSources::byKind($targetType) ?? throw new NotFoundHttpException('Not found');
            $source->groupByUid($targetUid) ?? throw new NotFoundHttpException('Not found');
        }

        $forSite = $forSiteUid !== '' ? Sites::byUid($forSiteUid) : null;
        if ($forSite !== null) {
            $shared = match ($targetType) {
                'entryType' => $defaults->getEntryTypeDefaults($targetUid),
                'categoryGroup' => $defaults->getCategoryGroupDefaults($targetUid),
                default => ($source = PageSources::byKind($targetType)) !== null ? $defaults->getGroupDefaults($source, $targetUid) : [],
            };

            return self::inheritedForSite($defaults->effectiveSiteDefaults($forSite), $shared, $forSite);
        }

        return $defaults->effectiveSiteDefaults(Craft::$app->getSites()->getPrimarySite());
    }

    /**
     * What a defaults screen inherits, and the page its examples are
     * rendered with: the most recently updated one with an address,
     * preferably on the primary site, if the person may view it.
     *
     * @return array{0: array<string, mixed>, 1: Element|null}
     */
    private static function exampleTarget(string $targetType, string $targetUid, ?Site $forSite = null): array
    {
        $defaults = Plugin::getInstance()->getDefaults();
        // One site's values: its own pages, and its own defaults.
        $primary = $forSite ?? Craft::$app->getSites()->getPrimarySite();

        if ($targetType === 'site') {
            $site = Sites::byUid($targetUid) ?? throw new NotFoundHttpException('Site not found');
            $example = Entry::find()->siteId($site->id)->uri(ElementUrls::PAGES)->orderBy(['elements.dateUpdated' => SORT_DESC])->one();

            return [$defaults->builtInSiteDefaults(), self::viewableExample($example)];
        }

        if ($targetType === 'entryType') {
            $entryType = Craft::$app->getEntries()->getEntryTypeByUid($targetUid) ?? throw new NotFoundHttpException('Entry type not found');
            $query = Entry::find()->typeId($entryType->id);
        } elseif ($targetType === 'categoryGroup') {
            $group = Craft::$app->getCategories()->getGroupByUid($targetUid) ?? throw new NotFoundHttpException('Category group not found');
            $query = Category::find()->groupId($group->id);
        } else {
            $source = PageSources::byKind($targetType) ?? throw new NotFoundHttpException('Not found');
            $group = $source->groupByUid($targetUid) ?? throw new NotFoundHttpException('Not found');
            $query = $source->elementType()::find();
            $source->restrictQuery($query, $group->id);
        }

        // The primary site first; another site only when it has none. Two
        // plain queries are much cheaper than one with unique() on big sites.
        $query->uri(ElementUrls::PAGES)->orderBy(['elements.dateUpdated' => SORT_DESC]);
        $example = (clone $query)->siteId($primary->id)->one() ?? (clone $query)->site('*')->one();

        return [$defaults->effectiveSiteDefaults($primary), self::viewableExample($example)];
    }

    private static function canEdit(): bool
    {
        return Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
    }
}
