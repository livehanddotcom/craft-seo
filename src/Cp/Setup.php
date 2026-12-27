<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Feature;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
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

    /** User preference: {closed: bool, confirmed: list<string>}. */
    public const PREFERENCE = 'livehandSeoSetup';

    /**
     * The steps this user can see, in order, with whether each is done.
     *
     * @return array<string, array{done: bool, optional: bool}>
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
     * so isn't run on every control panel page.
     *
     * @return array<string, array{done: bool, optional: bool}>
     */
    private function requiredSteps(User $user): array
    {
        $confirmed = $this->preference($user)['confirmed'];
        $steps = [];
        if ($user->can(Plugin::PERMISSION_DEFAULTS)) {
            $steps[self::STEP_IDENTITY] = ['done' => $this->hasIdentity(), 'optional' => false];
            $steps[self::STEP_DEFAULTS] = ['done' => $this->hasDefaults() || in_array(self::STEP_DEFAULTS, $confirmed, true), 'optional' => false];
        }
        // Adding a field changes entry types, which only admins can do.
        if ($user->isAdmin()) {
            $steps[self::STEP_FIELD] = ['done' => $this->hasSeoField(), 'optional' => true];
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
        foreach ($user !== null ? $this->requiredSteps($user) : [] as $key => $step) {
            if ($key !== self::STEP_DOCTOR && !$step['optional'] && !$step['done']) {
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

    /** @return array{closed: bool, confirmed: list<string>} */
    private function preference(User $user): array
    {
        $value = app(\CraftCms\Cms\User\Users::class)->getUserPreference((int)$user->getCraftUserId(), self::PREFERENCE);
        $value = is_array($value) ? $value : [];
        $confirmed = is_array($value['confirmed'] ?? null) ? array_values(array_filter($value['confirmed'], 'is_string')) : [];

        return ['closed' => ($value['closed'] ?? false) === true, 'confirmed' => $confirmed];
    }

    /** @param array{closed: bool, confirmed: list<string>} $preference */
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
     * Entry types whose entries have pages, each with whether its layout
     * has an SEO field.
     *
     * @return list<array{entryType: EntryType, hasField: bool}>
     */
    public function seoFieldStatus(): array
    {
        $types = [];
        foreach (app(\CraftCms\Cms\Section\Sections::class)->getAllSections() as $section) {
            $hasUrls = false;
            foreach ($section->getSiteSettings() as $settings) {
                $hasUrls = $hasUrls || $settings->hasUrls;
            }
            if (!$hasUrls) {
                continue;
            }
            foreach ($section->getEntryTypes() as $entryType) {
                $types[$entryType->id] ??= [
                    'entryType' => $entryType,
                    'hasField' => self::layoutHasSeoField($entryType),
                ];
            }
        }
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
        return SeoField::first(app(\CraftCms\Cms\Field\Fields::class)->getAllFields());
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
        $fields = app(\CraftCms\Cms\Field\Fields::class);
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

    private function hasSeoField(): bool
    {
        foreach ($this->seoFieldStatus() as $row) {
            if ($row['hasField']) {
                return true;
            }
        }

        return false;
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
