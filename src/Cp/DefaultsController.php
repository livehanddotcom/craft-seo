<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Feature;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Plugin;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\FieldLayout\FieldLayout;
use LiveHand\Seo\Publishing\Defaults;
use LiveHand\Seo\Publishing\Documents;
use LiveHand\Seo\Engine\Schema\EntityList;
use LiveHand\Seo\Engine\Schema\EntityProperty;
use LiveHand\Seo\Engine\Schema\EntityTypes;
use LiveHand\Seo\Engine\Schema\PageType;
use LiveHand\Seo\Engine\Template\SafeTokenEngine;
use LiveHand\Seo\Engine\Template\TemplateSyntaxError;

final class DefaultsController extends Screen
{
    private const LARGE_REFRESH = 20000;

    public function index()
    {
        Gate::authorize(Plugin::PERMISSION_DEFAULTS);
        $defaults = app(Defaults::class);
        // Those of blocks (a question in a list, say) have no pages for these to apply to.
        $withPages = app(Setup::class)->entryTypesWithPages();
        $entryTypes = app(\CraftCms\Cms\Entry\EntryTypes::class)->getAllEntryTypes()->filter(static fn(EntryType $type): bool => isset($withPages[(int)$type->id])
            || $defaults->getEntryTypeDefaults($type->uid) !== []
            || $defaults->sitesWithOverrides(Defaults::KIND_ENTRY_TYPES, $type->uid) !== [])->all();
        usort($entryTypes, static fn(EntryType $a, EntryType $b): int => strcasecmp($a->name, $b->name));

        $imports = request()->user()->isAdmin() ? app(Setup::class)->importSources() : [];
        return $this->screen(Text::t('SEO defaults'))->contentTemplate('livehand-seo/defaults/_index', [
            'sites' => app(\CraftCms\Cms\Site\Sites::class)->getAllSites()->all(),
            'entryTypes' => $entryTypes,
            'defaults' => $defaults,
            'canTransfer' => request()->user()->isAdmin() && Feature::SettingsTransfer->enabled(),
            'canImportSeomatic' => isset($imports['seomatic']),
            'canImportEther' => isset($imports['ether']),
            'canImportSeomate' => isset($imports['seomate']),
            'readOnly' => !self::canEdit(),
        ]);
    }

    /**
     * @param array<string, mixed>|null $values posted values after a failed save
     * @param array<string, string>|null $errors
     */
    public function editSite(string $siteHandle, ?array $values = null, ?array $errors = null)
    {
        Gate::authorize(Plugin::PERMISSION_DEFAULTS);
        $site = app(\CraftCms\Cms\Site\Sites::class)->getSiteByHandle($siteHandle)
            ?? throw new NotFoundHttpException('Site not found');
        $defaults = app(Defaults::class);
        $values ??= $defaults->getSiteDefaults($site->uid);
        [$builtIn, $example] = self::exampleTarget('site', $site->uid);

        return $this->form(
            title: Text::t('SEO defaults for {site}', ['site' => Text::name($site->getName())]),
            targetType: 'site',
            targetUid: $site->uid,
            values: $values,
            errors: $errors ?? [],
            inherited: $builtIn,
            inheritedLabel: Text::t('Leave blank to use the plugin’s default.'),
            example: $example,
            examples: $defaults->examples(array_merge($builtIn, $values), $example),
            siteName: $site->getName(),
        );
    }

    /**
     * @param array<string, mixed>|null $values posted values after a failed save
     * @param array<string, string>|null $errors
     */
    public function editEntryType(int $entryTypeId, ?array $values = null, ?array $errors = null)
    {
        Gate::authorize(Plugin::PERMISSION_DEFAULTS);
        $entryType = app(\CraftCms\Cms\Entry\EntryTypes::class)->getEntryTypeById($entryTypeId)
            ?? throw new NotFoundHttpException('Entry type not found');
        $defaults = app(Defaults::class);
        $forSite = $this->forSite();
        $shared = $defaults->getEntryTypeDefaults($entryType->uid);
        $values ??= $forSite !== null ? $defaults->getSiteOverrides($forSite->uid, Defaults::KIND_ENTRY_TYPES, $entryType->uid) : $shared;
        [$inherited, $example] = self::exampleTarget('entryType', $entryType->uid, $forSite);
        $inherited = self::inheritedForSite($inherited, $shared, $forSite);

        return $this->form(
            title: Text::t('SEO defaults for “{entryType}” entries', ['entryType' => Text::name($entryType->name)]),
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

    private function forSite(): ?Site
    {
        $handle = request()->query('forSite');
        if (!is_string($handle) || $handle === '' || count(app(\CraftCms\Cms\Site\Sites::class)->getAllSites()) < 2) {
            return null;
        }

        return app(\CraftCms\Cms\Site\Sites::class)->getSiteByHandle($handle) ?? throw new NotFoundHttpException('Site not found');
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
            ? Text::t('Leave blank to use the value for all sites.')
            : Text::t('Leave blank to use the site default.');
    }

    public function save()
    {
        Gate::authorize(Plugin::PERMISSION_DEFAULTS);
        if (!self::canEdit()) {
            throw new AccessDeniedHttpException('SEO defaults can only be changed where admin changes are allowed.');
        }

        $targetType = Input::text($this->required('targetType'));
        $targetUid = Input::text($this->required('targetUid'));
        $posted = request()->input('defaults');
        $posted = self::normalizeImage(self::normalizeFlags(is_array($posted) ? $posted : []));
        $values = Defaults::clean($posted);

        $layout = null;
        $siteErrors = [];
        $site = null;
        if ($targetType === 'site') {
            $site = app(Sites::class)->getAllSites(true)->firstWhere('uid', $targetUid) ?? throw new BadRequestHttpException('Unknown site');
            // Custom JSON-LD, image fields and products, events, … are set per entry type.
            unset($values['jsonLd'], $values['ogImageField'], $values[Defaults::SCHEMA_PROPERTIES], $values[Defaults::SCHEMA_LISTS]);
            if (PageType::tryFrom((string)($values['schemaType'] ?? ''))?->isEntity()) {
                $siteErrors['schemaType'] = Text::t('Set products, events, profiles and the other things a page can be about on their entry types.');
            }
        } else {
            unset($values['siteName'], $values[Defaults::VERIFICATION]); // site settings
            $layout = match ($targetType) {
                'entryType' => app(\CraftCms\Cms\Entry\EntryTypes::class)->getEntryTypeByUid($targetUid)?->getFieldLayout(),
                default => null,
            };
        }

        // One site's values for a type: only what can differ per site.
        $forSiteUid = Input::text(request()->input('forSiteUid'));
        $forSite = $forSiteUid !== '' && $targetType !== 'site' ? app(Sites::class)->getAllSites(true)->firstWhere('uid', $forSiteUid) : null;
        if ($forSiteUid !== '' && $targetType !== 'site' && $forSite === null) {
            throw new BadRequestHttpException('Unknown site');
        }
        if ($forSite !== null) {
            $values = array_intersect_key($values, array_flip(Defaults::SITE_OVERRIDE_KEYS));
        }

        $defaults = app(Defaults::class);
        $errors = $siteErrors + $defaults->validate($values, $layout);
        if ($errors !== [] && !request()->expectsJson()) {
            $this->setFailFlash(Text::t('Couldn’t save the defaults.'));
            if ($site !== null) {
                return $this->editSite($site->handle, $values, $errors);
            }
            $entryType = app(\CraftCms\Cms\Entry\EntryTypes::class)->getEntryTypeByUid($targetUid) ?? throw new BadRequestHttpException();
            return $this->editEntryType($entryType->id, $values, $errors);
        }
        if ($errors !== []) {
            return $this->asFailure(
                Text::t('Couldn’t save the defaults.'),
                ['errors' => $errors],
            );
        }

        if ($forSite !== null && $targetType === 'entryType' && app(\CraftCms\Cms\Entry\EntryTypes::class)->getEntryTypeByUid($targetUid) !== null) {
            $defaults->saveSiteOverrides($forSite->uid, Defaults::KIND_ENTRY_TYPES, $targetUid, $values);
        } elseif ($forSite !== null) {
            throw new BadRequestHttpException('Unknown entry type');
        } elseif ($targetType === 'site' && app(Sites::class)->getAllSites(true)->firstWhere('uid', $targetUid) !== null) {
            $defaults->saveSiteDefaults($targetUid, $values);
        } elseif ($targetType === 'entryType' && app(\CraftCms\Cms\Entry\EntryTypes::class)->getEntryTypeByUid($targetUid) !== null) {
            $defaults->saveEntryTypeDefaults($targetUid, $values);
        } else {
            throw new BadRequestHttpException('Unknown site or entry type');
        }

        // Nobody waits for the update: pages keep their current tags until
        // theirs are done. On a large site, say it takes a while.
        $pages = app(Findings::class)->checkedCount();
        if ($pages >= self::LARGE_REFRESH) {
            return $this->saved(Text::t('Defaults saved. {count, number} pages are being updated in the background, which takes a few minutes on a site this size. Until then, pages keep their current tags.', ['count' => $pages]));
        }

        return $this->saved(Text::t('Defaults saved. Pages are being updated in the background.'));
    }

    /**
     * Copy a site's defaults to other sites: which settings, and which sites.
     */
    public function copySite(string $siteHandle)
    {
        Gate::authorize(Plugin::PERMISSION_DEFAULTS);
        $sites = app(\CraftCms\Cms\Site\Sites::class);
        $site = $sites->getSiteByHandle($siteHandle) ?? throw new NotFoundHttpException('Site not found');
        $values = app(Defaults::class)->getSiteDefaults($site->uid);
        $image = is_string($values['ogImage'] ?? null) ? Asset::find()->uid($values['ogImage'])->site('*')->one() : null;
        $others = array_values(array_filter($sites->getAllSites()->all(), static fn($s): bool => $s->id !== $site->id));
        $readOnly = !self::canEdit();

        return $this->screen(Text::t('Copy {site}’s defaults to other sites', ['site' => Text::name($site->getName())]))
            ->addCrumb(Text::t('SEO defaults'), 'livehand/seo/defaults')
            ->addCrumb(Text::name($site->getName()), 'livehand/seo/defaults/sites/' . $site->handle)
            ->contentTemplate('livehand-seo/defaults/_copy', [
                'site' => $site,
                'values' => $values,
                'image' => $image,
                'others' => $others,
                'severalGroups' => count(app(\CraftCms\Cms\Site\SiteGroups::class)->getAllGroups()) > 1,
                'readOnly' => $readOnly,
            ]);
    }

    public function copySiteDefaults()
    {
        Gate::authorize(Plugin::PERMISSION_DEFAULTS);
        if (!self::canEdit()) {
            throw new AccessDeniedHttpException('SEO defaults can only be changed where admin changes are allowed.');
        }
        $sites = app(\CraftCms\Cms\Site\Sites::class);
        $from = app(Sites::class)->getAllSites(true)->firstWhere('uid', Input::text($this->required('fromSiteUid')))
            ?? throw new BadRequestHttpException('Unknown site');
        $defaults = app(Defaults::class);
        $source = $defaults->getSiteDefaults($from->uid);

        $keys = request()->input('keys');
        $keys = array_values(array_intersect(is_array($keys) ? array_map('strval', $keys) : [], array_keys($source)));
        $posted = request()->input('sites');
        $targets = array_filter($sites->getAllSites(true)->all(), static fn($s): bool => $s->id !== $from->id
            && ($posted === '*' || (is_array($posted) && in_array((string)$s->id, array_map('strval', $posted), true))));
        $siteUids = array_values(array_map(static fn($s): string => $s->uid, $targets));

        if ($keys === [] || $siteUids === []) {
            return $this->asFailure(Text::t('Choose at least one setting and one site.'));
        }

        $changed = $defaults->copySiteDefaults($from->uid, $siteUids, $keys);
        if ($changed === []) {
            return $this->saved(Text::t('Nothing to copy: those sites already have these settings.'));
        }
        $message = Text::t('Copied to {count, plural, =1{1 site} other{# sites}}. Pages are being updated in the background.', ['count' => count($changed)]);
        $pages = app(Findings::class)->checkedCount();
        if ($pages >= self::LARGE_REFRESH) {
            $message = Text::t('Copied to {count, plural, =1{1 site} other{# sites}}. {pages, number} pages are being updated in the background, which takes a few minutes on a site this size. Until then, pages keep their current tags.', ['count' => count($changed), 'pages' => $pages]);
        }

        return $this->saved($message);
    }

    private static function tabs(string $targetType, array $errors, bool $forSite = false): array
    {
        $tabs = [
            'lh-seo-tab-text' => Text::t('Titles and descriptions'),
            'lh-seo-tab-social' => Text::t('Social'),
            'lh-seo-tab-visibility' => Text::t('Search visibility'),
        ];
        // Structured data is the same on every site.
        if (!$forSite) {
            $tabs['lh-seo-tab-schema'] = Text::t('Structured data');
        }
        if ($targetType === 'site') {
            $tabs['lh-seo-tab-verification'] = Text::t('Verification');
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

    private function form(
        string $title,
        string $targetType,
        string $targetUid,
        array $values,
        array $errors,
        array $inherited,
        string $inheritedLabel,
        ?Entry $example,
        array $examples,
        ?string $siteName = null,
        ?FieldLayout $layout = null,
        ?Site $forSite = null,
        ?string $kind = null,
    ): CpScreenResponse {
        $readOnly = !self::canEdit();
        $schema = $example !== null ? app(Documents::class)->preview($example)['schema'] : null;
        $image = is_string($values['ogImage'] ?? null) ? Asset::find()->uid($values['ogImage'])->site('*')->one() : null;

        $site = $targetType === 'site' ? app(Sites::class)->getAllSites(true)->firstWhere('uid', $targetUid) : null;
        $siteCrumb = $site !== null
            ? SiteMenu::crumb(app(\CraftCms\Cms\Site\Sites::class)->getAllSites()->all(), $site, ['path' => static fn(Site $s): string => 'livehand/seo/defaults/sites/' . $s->handle])
            : null;
        // A type's defaults: "All sites" or one site's own values.
        if ($targetType !== 'site') {
            $siteCrumb = SiteMenu::crumb(app(\CraftCms\Cms\Site\Sites::class)->getAllSites()->all(), $forSite, ['allSites' => true]);
        }

        return $this->screen($title, $siteCrumb)
            ->addCrumb(Text::t('SEO defaults'), 'livehand/seo/defaults')
            ->contentTemplate('livehand-seo/defaults/_form', [
                'tabs' => self::tabs($targetType, $errors, $forSite !== null),
                'targetType' => $targetType,
                'targetUid' => $targetUid,
                'forSite' => $forSite,
                // Sites with their own values for this type, for the note on the screen for all sites.
                'overrideSites' => $forSite === null && $kind !== null
                    ? array_values(array_filter(array_map(
                        static fn(string $uid): ?Site => app(Sites::class)->getAllSites(true)->firstWhere('uid', $uid),
                        app(Defaults::class)->sitesWithOverrides($kind, $targetUid),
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
                'mappableFields' => $targetType !== 'site' ? MappableFields::forLayout($layout) : [],
                'listFields' => $targetType !== 'site' ? Defaults::listFields($layout) : [],
                'schemaLists' => Defaults::schemaLists($values),
                'paywallAvailable' => Feature::ExtendedSchema->enabled(),
                'schema' => $schema,
                'structuredDataEnabled' => Plugin::settings()->structuredDataEnabled,
                'entityTypes' => Feature::ExtendedSchema->enabled() && $targetType !== 'site' ? self::entityTypes() : [],
                'schemaProperties' => Defaults::schemaProperties($values),
                'readOnly' => $readOnly,
                'copyUrl' => !$readOnly && Feature::CopySiteDefaults->enabled() && $targetType === 'site' && count(app(\CraftCms\Cms\Site\Sites::class)->getAllSites()) > 1
                    ? self::copyUrl($targetUid)
                    : null,
            ]);
    }

    /**
     * The entity content types and their properties, for the form.
     *
     * @return list<array{type: string, label: string, properties: list<EntityProperty>, lists: list<EntityList>}>
     */
    private static function entityTypes(): array
    {
        $labels = [
            PageType::Product->value => Text::t('Product'),
            PageType::Event->value => Text::t('Event'),
            PageType::Recipe->value => Text::t('Recipe'),
            PageType::JobPosting->value => Text::t('Job posting'),
            PageType::VideoObject->value => Text::t('Video'),
            PageType::SoftwareApplication->value => Text::t('Software app'),
            PageType::Course->value => Text::t('Course'),
            PageType::Dataset->value => Text::t('Dataset'),
            PageType::Service->value => Text::t('Service'),
            PageType::ProfilePage->value => Text::t('Profile page (a person)'),
            PageType::FAQPage->value => Text::t('FAQ page'),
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
        $asset = is_scalar($id) && ctype_digit((string)$id) ? Asset::find()->id((int)$id)->site('*')->one() : null;
        // An ID that isn't an asset stays, so validation reports it.
        $posted['ogImage'] = $asset instanceof Asset ? $asset->uid : (is_scalar($id) && (string)$id !== '' ? (string)$id : null);

        return $posted;
    }

    private static function copyUrl(string $siteUid): ?string
    {
        $site = app(Sites::class)->getAllSites(true)->firstWhere('uid', $siteUid);

        return $site !== null ? 'livehand/seo/defaults/sites/' . $site->handle . '/copy' : null;
    }

    /**
     * The examples for templates as typed, before saving: the defaults
     * screen asks for them as the person types.
     */
    public function preview()
    {
        Gate::authorize(Plugin::PERMISSION_DEFAULTS);
        // Where defaults can't be saved, there's nothing to preview.
        if (!self::canEdit()) {
            throw new AccessDeniedHttpException('Defaults can’t be changed here.');
        }
        $targetType = Input::text($this->required('targetType'));
        $targetUid = Input::text($this->required('targetUid'));
        $posted = request()->input('defaults');
        $posted = is_array($posted) ? $posted : [];
        // The example the screen showed, looked up by its ID rather than
        // searched for again on every keystroke.
        $inherited = self::inheritedFor($targetType, $targetUid, Input::text(request()->input('forSiteUid')));

        $query = Entry::find()->id((int)request()->input('exampleId'))->status(null);
        if ($id = (int)request()->input('exampleSiteId')) {
            $query->siteId($id);
        }
        $example = self::viewableExample($query->one());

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

        return response()->json([
            'examples' => $example !== null ? app(Defaults::class)->examples(array_merge($inherited, $values), $example) : [],
            'invalid' => $invalid,
        ]);
    }

    /** The example, if the person may see it: its fields are shown. */
    public static function viewableExample(mixed $element): ?Entry
    {
        $user = \CraftCms\Cms\currentUserElement();

        return $element instanceof Entry && $user !== null && $element->canView($user)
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
        $defaults = app(Defaults::class);
        if ($targetType === 'site') {
            app(Sites::class)->getAllSites(true)->firstWhere('uid', $targetUid) ?? throw new BadRequestHttpException('Site not found');

            return $defaults->builtInSiteDefaults();
        }
        if ($targetType === 'entryType') {
            app(\CraftCms\Cms\Entry\EntryTypes::class)->getEntryTypeByUid($targetUid) ?? throw new BadRequestHttpException('Entry type not found');
        } else {
            throw new BadRequestHttpException();
        }

        $forSite = $forSiteUid !== '' ? app(Sites::class)->getAllSites(true)->firstWhere('uid', $forSiteUid) : null;
        if ($forSite !== null) {
            $shared = $defaults->getEntryTypeDefaults($targetUid);

            return self::inheritedForSite($defaults->effectiveSiteDefaults($forSite), $shared, $forSite);
        }

        return $defaults->effectiveSiteDefaults(app(\CraftCms\Cms\Site\Sites::class)->getPrimarySite());
    }

    /**
     * What a defaults screen inherits, and the page its examples are
     * rendered with: the most recently updated one with an address,
     * preferably on the primary site, if the person may view it.
     *
     * @return array{0: array<string, mixed>, 1: Entry|null}
     */
    private static function exampleTarget(string $targetType, string $targetUid, ?Site $forSite = null): array
    {
        $defaults = app(Defaults::class);
        // One site's values: its own pages, and its own defaults.
        $primary = $forSite ?? app(\CraftCms\Cms\Site\Sites::class)->getPrimarySite();

        if ($targetType === 'site') {
            $site = app(Sites::class)->getAllSites(true)->firstWhere('uid', $targetUid) ?? throw new NotFoundHttpException('Site not found');
            $example = Entry::find()->siteId($site->id)->whereNotNull('elements_sites.uri')->orderByDesc('elements.dateUpdated')->one();

            return [$defaults->builtInSiteDefaults(), self::viewableExample($example)];
        }

        if ($targetType === 'entryType') {
            $entryType = app(\CraftCms\Cms\Entry\EntryTypes::class)->getEntryTypeByUid($targetUid) ?? throw new NotFoundHttpException('Entry type not found');
            $query = Entry::find()->typeId($entryType->id);
        } else {
            throw new NotFoundHttpException();
        }

        // The primary site first; another site only when it has none. Two
        // plain queries are much cheaper than one with unique() on big sites.
        $query->whereNotNull('elements_sites.uri')->orderByDesc('elements.dateUpdated');
        $example = (clone $query)->siteId($primary->id)->one() ?? (clone $query)->site('*')->one();

        return [$defaults->effectiveSiteDefaults($primary), self::viewableExample($example)];
    }

    private function saved(string $message)
    {
        return request()->expectsJson() ? $this->asSuccess($message)
            : $this->redirect('livehand/seo/defaults')->with('success', $message);
    }

    private static function canEdit(): bool
    {
        return app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges;
    }
}
