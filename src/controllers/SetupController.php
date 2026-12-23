<?php

namespace livehand\seo\controllers;

use Craft;
use livehand\seo\helpers\ElementUrls;
use livehand\seo\helpers\FieldPath;
use livehand\seo\helpers\Input;
use craft\elements\Entry;
use craft\elements\User;
use craft\fields\PlainText;
use craft\helpers\UrlHelper;
use craft\models\EntryType;
use craft\models\Section;
use craft\web\Controller;
use livehand\seo\engine\Crawl\CrawlPolicy;
use livehand\seo\Feature;
use livehand\seo\Plugin;
use livehand\seo\services\Defaults;
use livehand\seo\services\Identity;
use livehand\seo\services\Setup;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Setup after install: one screen per step (import from another SEO
 * plugin, identity, entry type defaults, crawler policy, Doctor), each
 * saving through the same services as the full screens. Each step only
 * asks for the essentials and links to its full screen for the rest.
 *
 * Steps that save project config are read-only where admin changes aren't
 * allowed, like the screens they stand in for.
 */
class SetupController extends Controller
{
    /** Keys the defaults step edits; everything else in an entry type's defaults stays. */
    private const DEFAULT_KEYS = ['title', 'description', 'ogImageField'];

    /** Keys the identity step edits; the rest of the identity stays. */
    private const IDENTITY_KEYS = ['type', 'displayName', 'logo', 'sameAs'];

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        if (!Plugin::getInstance()->hasFeature(Feature::SetupWizard)) {
            throw new NotFoundHttpException();
        }
        if ($this->setup()->steps() === []) {
            throw new ForbiddenHttpException('You don’t have access to any setup steps.');
        }

        return true;
    }

    /** Opens the first step that isn't done, or the summary. */
    public function actionIndex(): Response
    {
        $steps = $this->setup()->steps();
        foreach ($steps as $key => $step) {
            if (!$step['done'] && !$step['optional']) {
                return $this->redirect('livehand/seo/setup/' . $key);
            }
        }

        // Everything's done: a detected import is still worth a look.
        return $this->redirect('livehand/seo/setup/' . (isset($steps[Setup::STEP_IMPORT]) ? Setup::STEP_IMPORT : Setup::STEP_DONE));
    }

    /**
     * @param array<string, mixed>|null $values posted values after a failed save
     * @param array<string, string>|null $errors
     */
    public function actionStep(string $step, ?array $values = null, ?array $errors = null): Response
    {
        $steps = $this->setup()->steps();
        if ($step !== Setup::STEP_DONE && !isset($steps[$step])) {
            throw new NotFoundHttpException('Setup step not found');
        }
        $readOnly = !self::canEdit();
        $next = $this->nextStep($step, $steps);
        $variables = match ($step) {
            Setup::STEP_IMPORT => ['sources' => $this->setup()->importSources()],
            Setup::STEP_IDENTITY => $this->identityVariables($values, $errors ?? []),
            Setup::STEP_DEFAULTS => $this->defaultsVariables($values, $errors ?? []),
            Setup::STEP_CRAWLERS => $this->crawlerVariables(),
            Setup::STEP_FIELD => ['rows' => $this->setup()->seoFieldStatus(), 'existing' => $this->setup()->existingSeoField()],
            Setup::STEP_DOCTOR => $this->doctorVariables(),
            default => [],
        };

        $response = $this->asCpScreen()
            ->title(Craft::t('livehand-seo', 'Set up {name}', ['name' => Plugin::getInstance()->productName()]))
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_SETUP)
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->contentTemplate('livehand-seo/setup/_' . $step, $variables + [
                'readOnly' => $readOnly,
                'nextUrl' => 'livehand/seo/setup/' . $next,
                'steps' => $steps,
                'stepLabels' => self::stepLabels(),
            ])
            ->pageSidebarTemplate('livehand-seo/setup/_steps', [
                'steps' => $steps,
                'stepLabels' => self::stepLabels(),
                'current' => $step,
            ]);

        $saves = in_array($step, [Setup::STEP_IDENTITY, Setup::STEP_DEFAULTS, Setup::STEP_FIELD, Setup::STEP_CRAWLERS], true);
        if ($saves && !$readOnly) {
            $response
                ->action('livehand-seo/setup/save-' . $step)
                ->redirectUrl('livehand/seo/setup/' . $next)
                ->submitButtonLabel(Craft::t('livehand-seo', 'Save and continue'))
                ->additionalButtonsHtml(sprintf(
                    '<a class="btn" href="%s" data-lh-seo-setup-skip>%s</a>',
                    htmlspecialchars(UrlHelper::cpUrl('livehand/seo/setup/' . $next), ENT_QUOTES),
                    htmlspecialchars(Craft::t('livehand-seo', 'Skip'), ENT_QUOTES),
                ));
        } elseif ($step === Setup::STEP_DOCTOR) {
            // Continue (or Skip, before the first check) sits where the other steps' buttons do.
            $hasRun = ($variables['summary'] ?? null) !== null;
            $response->additionalButtonsHtml(sprintf(
                '<a class="btn%s" href="%s" data-lh-seo-setup-continue>%s</a>',
                $hasRun ? ' submit' : '',
                htmlspecialchars(UrlHelper::cpUrl('livehand/seo/setup/' . $next), ENT_QUOTES),
                htmlspecialchars(Craft::t('livehand-seo', $hasRun ? 'Continue' : 'Skip'), ENT_QUOTES),
            ));
        } elseif ($step === Setup::STEP_DONE) {
            $response
                ->action('livehand-seo/setup/close')
                ->redirectUrl('livehand')
                ->submitButtonLabel(Craft::t('livehand-seo', 'Finish setup'));
        } elseif ($saves) {
            $response->noticeHtml(Craft::t('livehand-seo', 'These settings are stored in project config. Change them where admin changes are allowed, then deploy.'));
        }

        return $response;
    }

    public function actionSaveIdentity(): ?Response
    {
        $this->requireSaving(Plugin::PERMISSION_DEFAULTS);
        $posted = $this->request->getBodyParam('identity');
        $posted = is_array($posted) ? $posted : [];
        // Only the fields this step shows are posted; clean those, keep the rest.
        [$clean, $errors] = Identity::clean(array_intersect_key($posted, array_flip(self::IDENTITY_KEYS)));
        unset($errors['displayName']);

        $service = Plugin::getInstance()->getIdentity();
        $group = $this->setup()->identityGroup();
        $config = array_diff_key($service->getConfig($group), array_flip(self::IDENTITY_KEYS)) + $clean;
        if (($clean['type'] ?? null) !== 'LocalBusiness') {
            unset($config['businessType'], $config['openingHours'], $config['priceRange'], $config['geo']);
        }
        if (!isset($config['displayName']) && count($config) > 1) {
            $errors['displayName'] = Craft::t('livehand-seo', 'Add a name, or clear the other fields to output no identity.');
        }

        if ($errors !== []) {
            return $this->asFailure(
                Craft::t('livehand-seo', 'Couldn’t save the identity.'),
                ['errors' => $errors],
                ['values' => $posted, 'errors' => $errors],
            );
        }

        $service->save($group, $config);
        $this->setup()->confirm($this->user(), Setup::STEP_IDENTITY);

        return $this->asSuccess(Craft::t('livehand-seo', 'Identity saved.'));
    }

    public function actionSaveDefaults(): ?Response
    {
        $this->requireSaving(Plugin::PERMISSION_DEFAULTS);
        $posted = $this->request->getBodyParam('entryTypes');
        $posted = is_array($posted) ? $posted : [];
        $defaults = Plugin::getInstance()->getDefaults();
        $entries = Craft::$app->getEntries();

        $changes = [];
        $errors = [];
        foreach ($posted as $uid => $values) {
            $entryType = is_string($uid) ? $entries->getEntryTypeByUid($uid) : null;
            if ($entryType === null || !is_array($values)) {
                continue;
            }
            $existing = $defaults->getEntryTypeDefaults($uid);
            $updated = self::applyDefaults($existing, $values);
            foreach ($defaults->validate(array_intersect_key($updated, array_flip(self::DEFAULT_KEYS)), $entryType->getFieldLayout()) as $key => $message) {
                $errors[$uid . '.' . $key] = $message;
            }
            if ($updated !== $existing) {
                $changes[$uid] = $updated;
            }
        }

        if ($errors !== []) {
            return $this->asFailure(
                Craft::t('livehand-seo', 'Couldn’t save the defaults.'),
                ['errors' => $errors],
                ['values' => $posted, 'errors' => $errors],
            );
        }

        foreach ($changes as $uid => $updated) {
            $defaults->saveEntryTypeDefaults($uid, $updated);
        }
        // Keeping the built-in defaults is a choice too: the step is done.
        $this->setup()->confirm($this->user(), Setup::STEP_DEFAULTS);

        return $this->asSuccess($changes !== []
            ? Craft::t('livehand-seo', 'Defaults saved. Pages are being updated in the background.')
            : Craft::t('livehand-seo', 'Defaults kept.'));
    }

    public function actionSaveCrawlers(): ?Response
    {
        $this->requireSaving(Plugin::PERMISSION_SETTINGS);
        $crawl = Plugin::getInstance()->getCrawl();
        $current = $crawl->policy();
        $preset = Input::text($this->request->getBodyParam('preset', ''));
        if ($preset !== 'custom' && !in_array($preset, CrawlPolicy::presetNames(), true)) {
            throw new BadRequestHttpException('Unknown preset');
        }
        // Content-Signal and hand-written rules are set on the full screen; keep them.
        $policy = $preset === 'custom' ? $current : CrawlPolicy::preset($preset, $current->contentSignal);
        $crawl->save($policy, $crawl->extraRules());
        $this->setup()->confirm($this->user(), Setup::STEP_CRAWLERS);

        return $this->asSuccess(Craft::t('livehand-seo', 'Crawler policy saved.'));
    }

    /**
     * Live examples for the defaults step: the templates as typed,
     * rendered against the entry type's example entry.
     */
    /**
     * Adds the SEO field (created on first use) to the chosen entry types,
     * on a new "SEO" tab at the end of each layout.
     */
    public function actionSaveField(): ?Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(true);
        $ids = array_map('intval', array_filter((array)$this->request->getBodyParam('entryTypeIds', []), 'is_numeric'));
        $entries = Craft::$app->getEntries();
        $chosen = array_values(array_filter(array_map(static fn(int $id): ?EntryType => $entries->getEntryTypeById($id), $ids)));
        if ($chosen === []) {
            // Nothing chosen: on to the next step.
            return $this->asSuccess();
        }

        try {
            $added = $this->setup()->addSeoField($chosen);
        } catch (\RuntimeException $e) {
            return $this->asFailure($e->getMessage());
        }

        return $this->asSuccess(Craft::t('livehand-seo', '{count, plural, =1{SEO field added to 1 entry type.} other{SEO field added to # entry types.}}', ['count' => $added]));
    }

    public function actionPreview(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requirePermission(Plugin::PERMISSION_DEFAULTS);
        $entryType = Craft::$app->getEntries()->getEntryTypeByUid(Input::text($this->request->getRequiredBodyParam('entryType')));
        if ($entryType === null) {
            throw new NotFoundHttpException('Entry type not found');
        }
        $values = $this->request->getBodyParam('values');
        $values = is_array($values) ? $values : [];
        $example = self::exampleEntry($entryType);

        return $this->asJson(['examples' => $this->examples($entryType, self::applyDefaults([], $values), $example)]);
    }

    /** Finish or skip setup: the nav stops offering it. */
    public function actionClose(): Response
    {
        $this->requirePostRequest();
        $this->setup()->close($this->user());

        return $this->redirectToPostedUrl(null, Plugin::NAV_URL);
    }

    /**
     * @param array<string, mixed>|null $values
     * @param array<string, string> $errors
     * @return array<string, mixed>
     */
    private function identityVariables(?array $values, array $errors): array
    {
        $service = Plugin::getInstance()->getIdentity();
        $group = $this->setup()->identityGroup();
        $config = $service->getConfig($group);
        $site = Craft::$app->getSites()->getPrimarySite();
        $logo = $values !== null && is_array($values['logo'] ?? null) && ($id = reset($values['logo'])) !== false
            ? Craft::$app->getAssets()->getAssetById((int)$id)
            : $service->logoAsset($config, $site);
        if ($values !== null) {
            $config = $values;
        }

        return [
            'config' => $config,
            'errors' => $errors,
            'logo' => $logo,
            'group' => $group,
            'siteName' => $site->getName(),
            'otherGroups' => count(Craft::$app->getSites()->getAllGroups()) > 1,
        ];
    }

    /**
     * Every entry type with pages (in a section with URLs), by section.
     *
     * @param array<string, mixed>|null $values
     * @param array<string, string> $errors
     * @return array<string, mixed>
     */
    private function defaultsVariables(?array $values, array $errors): array
    {
        $defaults = Plugin::getInstance()->getDefaults();
        $site = Craft::$app->getSites()->getPrimarySite();
        $siteDefaults = $defaults->effectiveSiteDefaults($site);
        $rows = [];
        $seen = [];
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            if (!self::hasUrls($section)) {
                continue;
            }
            foreach ($section->getEntryTypes() as $entryType) {
                // Entry types can be shared between sections: list each once.
                if (isset($seen[$entryType->uid])) {
                    continue;
                }
                $seen[$entryType->uid] = true;
                $stored = $defaults->getEntryTypeDefaults((string)$entryType->uid);
                $posted = $values[$entryType->uid] ?? null;
                $current = is_array($posted) ? self::applyDefaults([], $posted) : array_intersect_key($stored, array_flip(self::DEFAULT_KEYS));
                $example = self::exampleEntry($entryType);
                $rows[] = [
                    'section' => $section,
                    'entryType' => $entryType,
                    'values' => $current,
                    'example' => $example,
                    'examples' => $this->examples($entryType, $current, $example),
                    'imageFields' => Defaults::imageFields($entryType->getFieldLayout()),
                    'textFields' => self::textFields($entryType),
                ];
            }
        }

        return [
            'rows' => $rows,
            'errors' => $errors,
            'inheritedTitle' => is_string($siteDefaults['title'] ?? null) ? $siteDefaults['title'] : '',
            'inheritedDescription' => is_string($siteDefaults['description'] ?? null) ? $siteDefaults['description'] : '',
        ];
    }

    /** @return array<string, mixed> */
    private function crawlerVariables(): array
    {
        $crawl = Plugin::getInstance()->getCrawl();
        $policy = $crawl->policy();

        return [
            'presets' => CrawlPolicy::presetNames(),
            'current' => $policy->presetName() ?? 'custom',
            'physical' => $crawl->physicalFile() !== null,
            'enabled' => Plugin::getInstance()->getSettings()->robotsTxtEnabled,
        ];
    }

    /** @return array<string, mixed> */
    private function doctorVariables(): array
    {
        $doctor = Plugin::getInstance()->getDoctor();

        return [
            'summary' => $doctor->summary(),
            'running' => $doctor->isRunning(),
            'baseUrl' => Craft::$app->getSites()->getPrimarySite()->getBaseUrl(),
        ];
    }

    /**
     * What the templates produce for the example entry. An empty template
     * shows what the entry type inherits from the site.
     *
     * @param array<string, mixed> $values
     * @return array<string, string>
     */
    private function examples(EntryType $entryType, array $values, ?Entry $example): array
    {
        if ($example === null) {
            return [];
        }
        $defaults = Plugin::getInstance()->getDefaults();
        $templates = array_merge($defaults->effectiveSiteDefaults($example->getSite()), array_filter($values, static fn($value): bool => is_string($value) && $value !== ''));

        return array_intersect_key($defaults->examples($templates, $example), array_flip(['title', 'description']));
    }

    /** @return array<string, string> */
    private static function stepLabels(): array
    {
        return [
            Setup::STEP_IMPORT => Craft::t('livehand-seo', 'Import'),
            Setup::STEP_IDENTITY => Craft::t('livehand-seo', 'Identity'),
            Setup::STEP_DEFAULTS => Craft::t('livehand-seo', 'Page titles and descriptions'),
            Setup::STEP_FIELD => Craft::t('livehand-seo', 'Add the SEO field'),
            Setup::STEP_CRAWLERS => Craft::t('livehand-seo', 'Crawlers & AI'),
            Setup::STEP_DOCTOR => Craft::t('livehand-seo', 'Run the Doctor'),
            Setup::STEP_DONE => Craft::t('livehand-seo', 'Done'),
        ];
    }

    /**
     * Sets the step's keys from posted values: empty clears a key, so the
     * entry type inherits it again.
     *
     * @param array<string, mixed> $existing
     * @param array<array-key, mixed> $posted
     * @return array<string, mixed>
     */
    private static function applyDefaults(array $existing, array $posted): array
    {
        foreach (self::DEFAULT_KEYS as $key) {
            $value = is_string($posted[$key] ?? null) ? trim($posted[$key]) : '';
            if ($value === '') {
                unset($existing[$key]);
            } else {
                $existing[$key] = $value;
            }
        }

        return $existing;
    }

    /** The most recently updated entry of the type with a URL, preferably on the primary site. None if the person may not see it. */
    private static function exampleEntry(EntryType $entryType): ?Entry
    {
        $query = Entry::find()->typeId($entryType->id)->uri(ElementUrls::PAGES)->orderBy(['elements.dateUpdated' => SORT_DESC]);
        $example = DefaultsController::viewableExample((clone $query)->siteId(Craft::$app->getSites()->getPrimarySite()->id)->one()
            ?? $query->site('*')->one());

        return $example instanceof Entry ? $example : null;
    }

    /**
     * The entry type's plain text fields, as suggestions for the title and
     * description.
     *
     * @return array<string, string> names, by path (see FieldPath)
     */
    private static function textFields(EntryType $entryType): array
    {
        $fields = [];
        foreach (FieldPath::all($entryType->getFieldLayout()) as $path => [$field, $name]) {
            if ($field instanceof PlainText || $field::class === 'craft\\ckeditor\\Field') {
                $fields[$path] = $name;
            }
        }

        return $fields;
    }

    private static function hasUrls(Section $section): bool
    {
        foreach ($section->getSiteSettings() as $settings) {
            if ($settings->hasUrls) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, array{done: bool, optional: bool}> $steps
     */
    private function nextStep(string $step, array $steps): string
    {
        $keys = array_keys($steps);
        $index = array_search($step, $keys, true);

        return $index !== false && isset($keys[$index + 1]) ? $keys[$index + 1] : Setup::STEP_DONE;
    }

    private function requireSaving(string $permission): void
    {
        $this->requirePostRequest();
        $this->requirePermission($permission);
        if (!self::canEdit()) {
            throw new ForbiddenHttpException('These settings can only be changed where admin changes are allowed.');
        }
    }

    private function user(): User
    {
        return Craft::$app->getUser()->getIdentity() ?? throw new ForbiddenHttpException();
    }

    private function setup(): Setup
    {
        return Plugin::getInstance()->getSetup();
    }

    private static function canEdit(): bool
    {
        return Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
    }
}
