<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Feature;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Sections;
use CraftCms\Cms\Site\Data\SiteGroup;
use CraftCms\Cms\User\Contracts\CraftUser as User;
use LiveHand\Seo\Field\SeoField;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\Defaults;
use LiveHand\Seo\Publishing\FieldPath;

final class Setup
{
    public const STEP_IMPORT = 'import';
    public const STEP_IDENTITY = 'identity';
    public const STEP_DEFAULTS = 'defaults';
    public const STEP_FIELD = 'field';
    public const STEP_CRAWLERS = 'crawlers';
    public const STEP_DOCTOR = 'doctor';
    public const STEP_DONE = 'done';

    /** User preference: {closed: bool, confirmed: list<string>, opened: bool}. */
    public const PREFERENCE = 'livehandSeoSetup';

    /** For how many days after the install the navigation marks a setup nobody has opened. */
    private const NEW_DAYS = 14;

    /**
     * The steps this user can see, in order, with whether each is done.
     * A step done for a part has how much of it: "1 of 5".
     *
     * @return array<string, array{done: bool, optional: bool, progress?: array{done: int, all: int}}>
     */
    public function steps(?User $user = null): array
    {
        $user ??= \CraftCms\Cms\currentUser();
        if ($user === null) {
            return [];
        }

        $steps = [];
        if ($user->isAdmin() && $this->importSources() !== []) {
            $steps[self::STEP_IMPORT] = ['done' => false, 'optional' => true];
        }
        return $steps + $this->requiredSteps($user);
    }

    public function importSources(): array
    {
        $sources = [];
        if (Feature::Importers->enabled()) {
            foreach (ImportController::SOURCES as $source => $class) {
                if (app($class)->hasData()) {
                    $sources[$source] = ['name' => $class::SOURCE_NAME, 'url' => 'livehand/seo/import/'.$source];
                }
            }
        }

        return $sources;
    }

    /**
     * The steps other than import, which looks for other plugins' data and
     * so isn't run on every control panel page. Without the optional one
     * neither, which looks at every entry type.
     *
     * @return array<string, array{done: bool, optional: bool, progress?: array{done: int, all: int}}>
     */
    private function requiredSteps(User $user, bool $withOptional = true): array
    {
        $confirmed = $this->preference($user)['confirmed'];
        $steps = [];
        if ($user->can(Plugin::PERMISSION_DEFAULTS)) {
            $steps[self::STEP_IDENTITY] = ['done' => $this->hasIdentity(), 'optional' => false];
            $steps[self::STEP_DEFAULTS] = ['done' => $this->hasDefaults() || in_array(self::STEP_DEFAULTS, $confirmed, true), 'optional' => false];
        }
        // Adding a field changes entry types, which only admins can do.
        if ($user->isAdmin() && $withOptional) {
            $types = $this->seoFieldStatus();
            $progress = ['done' => count(array_filter(array_column($types, 'hasField'))), 'all' => count($types)];
            $steps[self::STEP_FIELD] = ['done' => $types !== [] && $progress['done'] === $progress['all'], 'optional' => true, 'progress' => $progress];
        }
        if ($user->can(Plugin::PERMISSION_SETTINGS)) {
            $steps[self::STEP_CRAWLERS] = ['done' => $this->hasCrawlPolicy(), 'optional' => false];
        }

        if ($user->can(Plugin::PERMISSION_ISSUES) && Feature::Doctor->enabled()) {
            $steps[self::STEP_DOCTOR] = ['done'=>app(\LiveHand\Seo\Background\Doctor::class)->summary() !== null, 'optional'=>false];
        }

        return $steps;
    }

    /**
     * Whether every settings step this user can take is done. The Doctor
     * step doesn't count: it's worth running from setup, but it also runs
     * by itself every day.
     */
    public function isComplete(?User $user = null): bool
    {
        $user ??= \CraftCms\Cms\currentUser();
        foreach ($user !== null ? $this->requiredSteps($user, withOptional: false) : [] as $key => $step) {
            if ($key !== self::STEP_DOCTOR && !$step['done']) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether to offer setup in the nav (and open it from the "LiveHand"
     * landing page): until it's complete, finished or skipped. Only where
     * admin changes are allowed, since most steps save project config; on
     * production the screen still opens from its URL, read-only.
     */
    public function shouldOffer(?User $user = null): bool
    {
        $user ??= \CraftCms\Cms\currentUser();
        if (!Feature::SetupWizard->enabled() || $user === null
            || !app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges
            || $this->preference($user)['closed']
        ) {
            return false;
        }

        return !$this->isComplete($user);
    }

    /**
     * Whether to point this user to the setup: the plugin was installed here
     * a short while ago, and they haven't opened it yet.
     */
    public function isNew(?User $user = null): bool
    {
        $user ??= \CraftCms\Cms\currentUser();
        if ($user === null || $this->preference($user)['opened'] || !$this->shouldOffer($user)) {
            return false;
        }
        $installed = app(Plugins::class)->getStoredPluginInfo('livehand-seo')['installDate'] ?? null;

        return $installed instanceof \DateTimeInterface && $installed > now()->subDays(self::NEW_DAYS);
    }

    /** Remembers that this user has seen the setup. */
    public function open(User $user): void
    {
        $preference = $this->preference($user);
        if (!$preference['opened']) {
            $this->savePreference($user, ['opened' => true] + $preference);
        }
    }

    /** Remembers that this user finished or skipped setup, so the nav stops offering it. */
    public function close(User $user): void
    {
        $this->savePreference($user, ['closed' => true] + $this->preference($user));
    }

    /** Remembers that this user saved a step, even if saving changed nothing. */
    public function confirm(User $user, string $step): void
    {
        $preference = $this->preference($user);
        if (!in_array($step, $preference['confirmed'], true)) {
            $preference['confirmed'][] = $step;
            $this->savePreference($user, $preference);
        }
    }

    /** Whether this user has saved the step before, whatever they chose. */
    public function isConfirmed(User $user, string $step): bool
    {
        return in_array($step, $this->preference($user)['confirmed'], true);
    }

    /** @return array{closed: bool, confirmed: list<string>, opened: bool} */
    private function preference(User $user): array
    {
        $value = app(\CraftCms\Cms\User\Users::class)->getUserPreference((int)$user->getCraftUserId(), self::PREFERENCE);
        $value = is_array($value) ? $value : [];
        $confirmed = is_array($value['confirmed'] ?? null) ? array_values(array_filter($value['confirmed'], 'is_string')) : [];

        return ['closed' => ($value['closed'] ?? false) === true, 'confirmed' => $confirmed, 'opened' => ($value['opened'] ?? false) === true];
    }

    /** @param array{closed: bool, confirmed: list<string>, opened: bool} $preference */
    private function savePreference(User $user, array $preference): void
    {
        app(\CraftCms\Cms\User\Users::class)->saveUserPreferences($user, [self::PREFERENCE => $preference]);
    }

    /** The site group the identity step edits: the primary site's. */
    public function identityGroup(): SiteGroup
    {
        return app(\CraftCms\Cms\Site\Sites::class)->getPrimarySite()->getGroup();
    }

    /**
     * Entry types whose entries have pages, by section. One that's shared
     * between sections is listed once, with the first.
     *
     * @return list<array{section: Section, entryType: EntryType}>
     */
    public function pageTypes(): array
    {
        $types = [];
        foreach (app(Sections::class)->getAllSections() as $section) {
            foreach ($section->getSiteSettings() as $settings) {
                if (!$settings->hasUrls) {
                    continue;
                }
                foreach ($section->getEntryTypes() as $entryType) {
                    $types[$entryType->id] ??= ['section' => $section, 'entryType' => $entryType];
                }
                break;
            }
        }

        return array_values($types);
    }

    /**
     * The entry types whose entries can have pages: those in a section, and
     * those of a Matrix field that gives its entries addresses.
     *
     * @return array<int, true> by ID
     */
    public function entryTypesWithPages(): array
    {
        $ids = [];
        foreach ($this->pageTypes() as ['entryType' => $entryType]) {
            $ids[(int)$entryType->id] = true;
        }
        foreach (app(Fields::class)->getFieldsByType(Matrix::class) as $field) {
            if (array_filter(array_column($field->siteSettings, 'uriFormat')) !== []) {
                foreach ($field->getEntryTypes() as $entryType) {
                    $ids[(int)$entryType->id] = true;
                }
            }
        }

        return $ids;
    }

    /**
     * Entry types whose entries have pages, each with whether its layout
     * has an SEO field.
     *
     * @return list<array{entryType: EntryType, hasField: bool}>
     */
    public function seoFieldStatus(): array
    {
        $types = array_map(static fn(array $type): array => [
            'entryType' => $type['entryType'],
            'hasField' => self::layoutHasSeoField($type['entryType']),
        ], $this->pageTypes());
        usort($types, static fn(array $a, array $b): int => strcasecmp($a['entryType']->name, $b['entryType']->name));

        return $types;
    }

    private static function layoutHasSeoField(EntryType $entryType): bool
    {
        return FieldPath::seo($entryType->getFieldLayout()->getCustomFields()) !== null;
    }

    /** The first SEO field on the site, if there is one. */
    public function existingSeoField(): ?SeoField
    {
        return SeoField::first(app(Fields::class)->getAllFields());
    }

    /**
     * Adds the SEO field (created on first use, translated per site) to
     * each entry type that doesn't have one, on a new "SEO" tab at the end
     * of its layout. Returns how many entry types got it.
     *
     * @param list<EntryType> $entryTypes
     * @throws \RuntimeException when the field or an entry type can't be saved
     */
    public function addSeoField(array $entryTypes): int
    {
        $entries = app(\CraftCms\Cms\Entry\EntryTypes::class);
        $field = null;
        $added = 0;
        foreach ($entryTypes as $entryType) {
            if (self::layoutHasSeoField($entryType)) {
                continue;
            }
            $field ??= $this->existingSeoField() ?? $this->createSeoField();
            $layout = $entryType->getFieldLayout();
            $tab = new FieldLayoutTab(['name' => Text::t('SEO')]);
            $tab->setLayout($layout);
            $tab->setElements([new CustomField($field)]);
            $layout->setTabs(array_merge($layout->getTabs(), [$tab]));
            $entryType->setFieldLayout($layout);
            if (!$entries->saveEntryType($entryType)) {
                throw new \RuntimeException(Text::t('Couldn’t add the SEO field to {type}.', ['type' => $entryType->name]));
            }
            $added++;
        }

        return $added;
    }

    private function createSeoField(): SeoField
    {
        $fields = app(Fields::class);
        $handle = 'seo';
        for ($i = 2; $fields->getFieldByHandle($handle) !== null; $i++) {
            $handle = 'seo' . $i;
        }
        $field = new SeoField([
            'name' => Text::t('SEO'),
            'handle' => $handle,
            'translationMethod' => 'site',
        ]);
        if (!$fields->saveField($field)) {
            throw new \RuntimeException('Couldn’t create the SEO field: ' . implode(' ', $field->errors()->all()));
        }

        return $field;
    }

    private function hasIdentity(): bool
    {
        $identities = app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class)->get(Identity::CONFIG_KEY);

        return is_array($identities) && $identities !== [];
    }

    private function hasDefaults(): bool
    {
        $defaults = app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class)->get(Defaults::CONFIG_KEY);
        if (!is_array($defaults)) {
            return false;
        }
        foreach ($defaults as $scope) {
            if (is_array($scope) && $scope !== []) {
                return true;
            }
        }

        return false;
    }

    private function hasCrawlPolicy(): bool
    {
        return app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class)->get(Crawl::CONFIG_KEY) !== null;
    }
}
