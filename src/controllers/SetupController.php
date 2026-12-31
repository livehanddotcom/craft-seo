<?php

namespace livehand\seo\controllers;

use Craft;
use livehand\seo\helpers\ContentUse;
use livehand\seo\helpers\ElementUrls;
use livehand\seo\helpers\FieldPath;
use livehand\seo\helpers\Input;
use livehand\seo\helpers\SearchAccess;
use livehand\seo\helpers\SiteContexts;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\UrlHelper;
use craft\models\EntryType;
use craft\models\Section;
use craft\queue\QueueInterface;
use craft\web\Controller;
use livehand\seo\engine\Crawl\CrawlPolicy;
use livehand\seo\engine\Schema\PageType;
use livehand\seo\engine\Setup\FieldUse;
use livehand\seo\engine\Setup\Suggestions;
use livehand\seo\engine\Sitemap\IndexNow;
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
    private const IDENTITY_KEYS = ['type', 'displayName', 'logo', 'sameAs', 'address'];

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
        $this->setup()->open($this->user());
        $readOnly = !self::canEdit();
        $next = $this->nextStep($step, $steps);
        $variables = match ($step) {
            Setup::STEP_IMPORT => ['sources' => $this->setup()->importSources()],
            Setup::STEP_IDENTITY => $this->identityVariables($values, $errors ?? []),
            Setup::STEP_DEFAULTS => $this->defaultsVariables($values, $errors ?? []),
            Setup::STEP_CRAWLERS => $this->crawlerVariables(),
            Setup::STEP_FIELD => ['rows' => $this->setup()->seoFieldStatus(), 'existing' => $this->setup()->existingSeoField()],
            Setup::STEP_DOCTOR => $this->doctorVariables(),
            default => $this->doneVariables(),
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
        $keys = array_flip(self::IDENTITY_KEYS);
        if (!is_array($posted['address'] ?? null)) {
            unset($keys['address']);
        }
        [$clean, $errors] = Identity::clean(array_intersect_key($posted, $keys));
        unset($errors['displayName']);

        $service = Plugin::getInstance()->getIdentity();
        $group = $this->setup()->identityGroup();
        $config = array_diff_key($service->getConfig($group), $keys) + $clean;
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
        $this->saveSearchSettings();
        $this->setup()->confirm($this->user(), Setup::STEP_CRAWLERS);

        return $this->asSuccess(Craft::t('livehand-seo', 'Crawler policy saved.'));
    }

    /**
     * The step's two plugin settings: large pictures in the results, and
     * IndexNow, whose key is made here so nobody has to know about it. Only
     * admins change plugin settings, and none that's in the config file.
     */
    private function saveSearchSettings(): void
    {
        $settings = $this->searchSettings();
        $changes = [];
        if (!$settings['largeImagePreviews']['disabled'] && $this->request->getBodyParam('largeImagePreviews') !== null) {
            $changes['largeImagePreviews'] = (bool)$this->request->getBodyParam('largeImagePreviews');
        }
        // Not every edition has IndexNow.
        $indexNow = $settings['indexNow'] ?? null;
        if ($indexNow !== null && !$indexNow['disabled'] && !$indexNow['on'] && $this->request->getBodyParam('indexNow')) {
            $changes['indexNowKey'] = IndexNow::generateKey();
        }
        Plugin::getInstance()->changeSettings($changes);
    }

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

    /**
     * Live examples for the defaults step: the templates as typed,
     * rendered against the entry type's example entry.
     */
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
     * Where nobody has chosen anything yet, the fields that fit best are
     * filled in. Saving confirms them. Everywhere else they're only offered.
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
        $canSuggest = self::canEdit();
        $isOpen = $canSuggest && $values === null && !$this->setup()->isConfirmed($this->user(), Setup::STEP_DEFAULTS);
        $rows = [];
        foreach ($this->setup()->pageTypes() as ['section' => $section, 'entryType' => $entryType]) {
            $stored = $defaults->getEntryTypeDefaults((string)$entryType->uid);
            $posted = $values[$entryType->uid] ?? null;
            $current = is_array($posted) ? self::applyDefaults([], $posted) : array_intersect_key($stored, array_flip(self::DEFAULT_KEYS));
            $suggestions = $canSuggest ? ContentUse::suggestions($entryType) : [];
            if ($isOpen && $current === []) {
                $current = array_column($suggestions, 'value', 'key');
                if (is_string($siteDefaults['description'] ?? null) && $siteDefaults['description'] !== '') {
                    unset($current['description']); // the site has one for every page
                }
            }
            $example = self::exampleEntry($entryType);
            $rows[] = [
                'section' => $section,
                'entryType' => $entryType,
                'values' => $current,
                'example' => $example,
                'examples' => $this->examples($entryType, $current, $example),
                'imageFields' => Defaults::imageFields($entryType->getFieldLayout()),
                'textFields' => self::textFields($entryType),
                'suggestions' => $suggestions,
                'question' => $canSuggest ? self::typeQuestion($section, $entryType) : null,
            ];
        }

        return [
            'rows' => $rows,
            'hasSuggestions' => $isOpen && array_filter(array_column($rows, 'suggestions')) !== [],
            'errors' => $errors,
            'inheritedTitle' => is_string($siteDefaults['title'] ?? null) ? $siteDefaults['title'] : '',
            'inheritedDescription' => is_string($siteDefaults['description'] ?? null) ? $siteDefaults['description'] : '',
        ];
    }

    /**
     * What kind of page an entry type's might be, to ask about, while it has
     * no content type. A name proves nothing, so nothing is filled in.
     * Products, events and such need their fields chosen as well: for those
     * it's a link to where that's done.
     *
     * @return array{type: string, text: string, help: string|null, url: string|null}|null
     */
    private static function typeQuestion(Section $section, EntryType $entryType): ?array
    {
        $plugin = Plugin::getInstance();
        $defaults = $plugin->getDefaults();
        $type = Suggestions::pageType([$entryType->name, (string)$entryType->handle, $section->name, (string)$section->handle], $section->type === Section::TYPE_SINGLE);
        $siteType = $defaults->getSiteDefaults(Craft::$app->getSites()->getPrimarySite()->uid)['schemaType'] ?? null;
        if ($type === null
            || $type->value === $siteType
            || ($defaults->getEntryTypeDefaults((string)$entryType->uid)['schemaType'] ?? '') !== ''
            || !$plugin->getDocuments()->structuredDataEnabled()
            || ($type->isEntity() && !$plugin->hasFeature(Feature::ExtendedSchema))
        ) {
            return null;
        }
        $text = match ($type) {
            PageType::BlogPosting => Craft::t('livehand-seo', 'These are blog posts'),
            PageType::NewsArticle => Craft::t('livehand-seo', 'These are news articles'),
            PageType::Article => Craft::t('livehand-seo', 'These are articles'),
            PageType::AboutPage => Craft::t('livehand-seo', 'This page says who is behind the site'),
            PageType::ContactPage => Craft::t('livehand-seo', 'This is the contact page'),
            PageType::Product => Craft::t('livehand-seo', 'Are these products? Choose the fields with the price and stock, and search engines can show them.'),
            PageType::Event => Craft::t('livehand-seo', 'Are these events? Choose the fields with the date and place, and search engines can show them.'),
            PageType::Recipe => Craft::t('livehand-seo', 'Are these recipes? Choose the fields with the picture and times, and search engines can show them.'),
            PageType::JobPosting => Craft::t('livehand-seo', 'Are these jobs? Choose the fields with the date and place, and Google can list them in its job search.'),
            PageType::Course => Craft::t('livehand-seo', 'Are these courses? Choose the fields that describe them, and Google can list them as courses.'),
            default => null,
        };

        return $text === null ? null : [
            'type' => $type->value,
            'text' => $text,
            'help' => $type->isArticle() ? Craft::t('livehand-seo', 'Then their structured data says so. That can help Google show a better title, picture and date.') : null,
            'url' => $type->isEntity() ? 'livehand/seo/defaults/entry-types/' . $entryType->id : null,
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
            'searchSettings' => $this->searchSettings(),
        ];
    }

    /**
     * The plugin settings on the crawlers step: whether each is on, and
     * whether it can be changed here.
     *
     * @return array<string, array{on: bool, disabled: bool, inFile: bool}>
     */
    private function searchSettings(): array
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $inFile = Craft::$app->getConfig()->getConfigFromFile($plugin->handle);
        $canEdit = self::canEdit() && Craft::$app->getUser()->getIsAdmin();
        $state = static fn(bool $isOn, string $key): array => [
            'on' => $isOn,
            'inFile' => is_array($inFile) && array_key_exists($key, $inFile),
            'disabled' => !$canEdit || (is_array($inFile) && array_key_exists($key, $inFile)),
        ];

        return ['largeImagePreviews' => $state($settings->largeImagePreviews, 'largeImagePreviews')]
            + ($plugin->hasFeature(Feature::IndexNow) ? ['indexNow' => $state($settings->indexNowKey !== '', 'indexNowKey')] : []);
    }

    /**
     * What the site has now, counted, for the end of the setup.
     *
     * @return array<string, mixed>
     */
    private function doneVariables(): array
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $findings = $plugin->getFindings();
        $counts = $findings->isChecking() ? $findings->counts() : [];
        $queue = Craft::$app->getQueue();
        // Only screens the person can open, as in the nav.
        $links = array_fill_keys(array_map(static fn(array $item): string => basename($item['url']), $plugin->cpNavItems()), true);
        $canChoose = self::canEdit() && isset($links['defaults']);
        $questions = [];
        foreach ($canChoose ? $this->setup()->pageTypes() : [] as ['section' => $section, 'entryType' => $entryType]) {
            $question = self::typeQuestion($section, $entryType);
            if ($question !== null && $question['url'] !== null) {
                $questions[] = $question + ['entryType' => $entryType];
            }
        }

        return [
            'access' => SearchAccess::note(),
            'pages' => $findings->isChecking() ? $findings->checkedCount() : 0,
            'withoutDescription' => $counts['description.missing'] ?? 0,
            'withoutImage' => $counts['social-image.missing'] ?? 0,
            'isUpdating' => $queue instanceof QueueInterface && ($queue->getHasWaitingJobs() || $queue->getHasReservedJobs()),
            'hasStructuredData' => $plugin->getDocuments()->structuredDataEnabled(),
            'hasSitemap' => $settings->sitemapsEnabled && $plugin->hasFeature(Feature::Sitemaps),
            'hasRobotsTxt' => $settings->robotsTxtEnabled,
            'identity' => $plugin->getIdentity()->forSite(Craft::$app->getSites()->getPrimarySite())?->name,
            'gaps' => $plugin->getIdentity()->gaps(),
            'doctor' => $plugin->hasFeature(Feature::Doctor) ? $plugin->getDoctor()->summary() : null,
            'questions' => $questions,
            'links' => $links,
            'hasGetFound' => isset($links['defaults'], $links['overview']) && $plugin->hasFeature(Feature::GetFound),
            'isLive' => SiteContexts::isProduction(),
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
            Setup::STEP_DOCTOR => Craft::t('livehand-seo', 'Check the live site'),
            Setup::STEP_DONE => Craft::t('livehand-seo', 'Done'),
        ];
    }

    /**
     * Sets the step's keys from posted values: empty clears a key, so the
     * entry type inherits it again. The content type is only a question
     * here, so no answer leaves it as it is.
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
        $type = PageType::tryFrom(is_string($posted['schemaType'] ?? null) ? $posted['schemaType'] : '');
        if ($type !== null && !$type->isEntity()) {
            $existing['schemaType'] = $type->value;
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
     * The entry type's text fields, to insert in the title and description.
     *
     * @return array<string, string> names, by path (see FieldPath)
     */
    private static function textFields(EntryType $entryType): array
    {
        $fields = [];
        foreach (FieldPath::all($entryType->getFieldLayout()) as $path => [$field, $name]) {
            if (in_array(ContentUse::kind($field), [FieldUse::TEXT, FieldUse::RICH_TEXT], true)) {
                $fields[$path] = $name;
            }
        }

        return $fields;
    }

    /**
     * @param array<string, array{done: bool, optional: bool, progress?: array{done: int, all: int}}> $steps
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
