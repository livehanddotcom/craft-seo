<?php

namespace livehand\seo\services;

use Craft;
use craft\base\Component;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\models\EntryType;
use craft\models\FieldLayoutTab;
use livehand\seo\fields\SeoField;
use craft\models\SiteGroup;
use livehand\seo\Feature;
use livehand\seo\Plugin;

/**
 * The setup screens shown after install: which steps the current user can
 * take, and which are done.
 *
 * Nothing is stored for the steps themselves: a step is done when its
 * setting exists (an identity, any defaults, a saved crawler policy, a
 * Doctor report), so a site configured by hand, by an import or by a
 * deploy counts as set up. Stored per user, as a user preference (it's
 * about that person's control panel, not the site): which steps they
 * saved as they were (keeping the built-in defaults leaves nothing in
 * project config), and that they finished or skipped setup.
 */
class Setup extends Component
{
    public const STEP_IMPORT = 'import';
    public const STEP_IDENTITY = 'identity';
    public const STEP_DEFAULTS = 'defaults';
    public const STEP_FIELD = 'field';
    public const STEP_CRAWLERS = 'crawlers';
    public const STEP_DOCTOR = 'doctor';
    public const STEP_DONE = 'done';

    /** In order. Import comes first, so imported settings show in the steps after it. */
    public const STEPS = [self::STEP_IMPORT, self::STEP_IDENTITY, self::STEP_DEFAULTS, self::STEP_FIELD, self::STEP_CRAWLERS, self::STEP_DOCTOR];

    /** User preference: {closed: bool, confirmed: list<string>}. */
    public const PREFERENCE = 'livehandSeoSetup';

    /**
     * The steps this user can see, in order, with whether each is done.
     * The import step only appears when another SEO plugin's data is found.
     *
     * @return array<string, array{done: bool, optional: bool}>
     */
    public function steps(?User $user = null): array
    {
        $user ??= Craft::$app->getUser()->getIdentity();
        if ($user === null) {
            return [];
        }
        $steps = [];
        if ($user->admin && $this->importSources() !== []) {
            $steps[self::STEP_IMPORT] = ['done' => false, 'optional' => true];
        }

        return $steps + $this->requiredSteps($user);
    }

    /**
     * The steps other than import, which looks for other plugins' data and
     * so isn't run on every control panel page.
     *
     * @return array<string, array{done: bool, optional: bool}>
     */
    private function requiredSteps(User $user): array
    {
        $plugin = Plugin::getInstance();
        $confirmed = $this->preference($user)['confirmed'];
        $steps = [];
        if ($user->can(Plugin::PERMISSION_DEFAULTS)) {
            $steps[self::STEP_IDENTITY] = ['done' => $this->hasIdentity(), 'optional' => false];
            $steps[self::STEP_DEFAULTS] = ['done' => $this->hasDefaults() || in_array(self::STEP_DEFAULTS, $confirmed, true), 'optional' => false];
        }
        // Adding a field changes entry types, which only admins can do.
        if ($user->admin) {
            $steps[self::STEP_FIELD] = ['done' => $this->hasSeoField(), 'optional' => true];
        }
        if ($user->can(Plugin::PERMISSION_SETTINGS)) {
            $steps[self::STEP_CRAWLERS] = ['done' => $this->hasCrawlPolicy(), 'optional' => false];
        }
        if ($user->can(Plugin::PERMISSION_ISSUES) && $plugin->hasFeature(Feature::Doctor)) {
            $steps[self::STEP_DOCTOR] = ['done' => $plugin->getDoctor()->summary() !== null, 'optional' => false];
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
        $user ??= Craft::$app->getUser()->getIdentity();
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
        $user ??= Craft::$app->getUser()->getIdentity();
        if ($user === null
            || !Plugin::getInstance()->hasFeature(Feature::SetupWizard)
            || !Craft::$app->getConfig()->getGeneral()->allowAdminChanges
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
        $value = Craft::$app->getUsers()->getUserPreference((int)$user->id, self::PREFERENCE);
        $value = is_array($value) ? $value : [];
        $confirmed = is_array($value['confirmed'] ?? null) ? array_values(array_filter($value['confirmed'], 'is_string')) : [];

        return ['closed' => ($value['closed'] ?? false) === true, 'confirmed' => $confirmed];
    }

    /** @param array{closed: bool, confirmed: list<string>} $preference */
    private function savePreference(User $user, array $preference): void
    {
        Craft::$app->getUsers()->saveUserPreferences($user, [self::PREFERENCE => $preference]);
    }

    /**
     * Other SEO plugins with data to import, and their import screens.
     *
     * @return list<array{name: string, url: string}>
     */
    public function importSources(): array
    {
        $plugin = Plugin::getInstance();
        if (!$plugin->hasFeature(Feature::Importers)) {
            return [];
        }
        $sources = [];
        if ($plugin->getSeomaticImport()->hasData()) {
            $sources[] = ['name' => 'SEOmatic', 'url' => 'livehand/seo/import/seomatic'];
        }
        if ($plugin->getEtherImport()->hasData()) {
            $sources[] = ['name' => 'SEO by Ether', 'url' => 'livehand/seo/import/ether'];
        }
        if ($plugin->getSeomateImport()->hasData()) {
            $sources[] = ['name' => 'SEOMate', 'url' => 'livehand/seo/import/seomate'];
        }

        return $sources;
    }

    /** The site group the identity step edits: the primary site's. */
    public function identityGroup(): SiteGroup
    {
        return Craft::$app->getSites()->getPrimarySite()->getGroup();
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
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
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

        return array_values($types);
    }

    private static function layoutHasSeoField(EntryType $entryType): bool
    {
        foreach ($entryType->getFieldLayout()->getCustomFields() as $field) {
            if ($field instanceof SeoField) {
                return true;
            }
        }

        return false;
    }

    /** The first SEO field on the site, if there is one. */
    public function existingSeoField(): ?SeoField
    {
        foreach (Craft::$app->getFields()->getAllFields() as $field) {
            if ($field instanceof SeoField) {
                return $field;
            }
        }

        return null;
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
        $entries = Craft::$app->getEntries();
        $field = null;
        $added = 0;
        foreach ($entryTypes as $entryType) {
            if (self::layoutHasSeoField($entryType)) {
                continue;
            }
            $field ??= $this->existingSeoField() ?? $this->createSeoField();
            $layout = $entryType->getFieldLayout();
            $tab = new FieldLayoutTab(['layout' => $layout, 'name' => Craft::t('livehand-seo', 'SEO')]);
            $tab->setElements([new CustomField($field)]);
            $layout->setTabs(array_merge($layout->getTabs(), [$tab]));
            $entryType->setFieldLayout($layout);
            if (!$entries->saveEntryType($entryType)) {
                throw new \RuntimeException(Craft::t('livehand-seo', 'Couldn’t add the SEO field to {type}.', ['type' => $entryType->name]));
            }
            $added++;
        }

        return $added;
    }

    private function createSeoField(): SeoField
    {
        $fields = Craft::$app->getFields();
        $handle = 'seo';
        for ($i = 2; $fields->getFieldByHandle($handle) !== null; $i++) {
            $handle = 'seo' . $i;
        }
        /** @var SeoField $field */
        $field = $fields->createField([
            'type' => SeoField::class,
            'name' => Craft::t('livehand-seo', 'SEO'),
            'handle' => $handle,
            'translationMethod' => \craft\base\Field::TRANSLATION_METHOD_SITE,
        ]);
        if (!$fields->saveField($field)) {
            throw new \RuntimeException('Couldn’t create the SEO field: ' . implode(' ', $field->getFirstErrors()));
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
        $identities = Craft::$app->getProjectConfig()->get(Identity::CONFIG_KEY);

        return is_array($identities) && $identities !== [];
    }

    private function hasDefaults(): bool
    {
        $defaults = Craft::$app->getProjectConfig()->get(Defaults::CONFIG_KEY);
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
        return Craft::$app->getProjectConfig()->get(Crawl::CONFIG_KEY) !== null;
    }
}
