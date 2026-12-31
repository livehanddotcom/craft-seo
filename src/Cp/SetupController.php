<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Background\CheckPages;
use LiveHand\Seo\Background\Doctor;
use LiveHand\Seo\Engine\Crawl\CrawlPolicy;
use LiveHand\Seo\Engine\Schema\PageType;
use LiveHand\Seo\Engine\Setup\FieldUse;
use LiveHand\Seo\Engine\Setup\Suggestions;
use LiveHand\Seo\Engine\Sitemap\IndexNow;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\Defaults;
use LiveHand\Seo\Publishing\Documents;

final class SetupController extends Screen
{
    private const DEFAULT_KEYS = ['title', 'description', 'ogImageField'];
    private const IDENTITY_KEYS = ['type', 'displayName', 'logo', 'sameAs', 'address'];

    private function steps(): array
    {
        $steps = $this->setup()->steps();
        abort_if($steps === [], 403);
        return $steps;
    }

    public function index()
    {
        $steps = $this->steps();
        foreach ($steps as $step => $state) {
            if (!$state['done'] && !$state['optional']) {
                return $this->redirect('livehand/seo/setup/'.$step);
            }
        }

        // Settings of another plugin are still worth a look.
        return $this->redirect('livehand/seo/setup/'.(isset($steps[Setup::STEP_IMPORT]) ? Setup::STEP_IMPORT : Setup::STEP_DONE));
    }

    public function step(string $step, ?array $values = null, array $errors = []): CpScreenResponse
    {
        $steps = $this->steps();
        abort_unless($step === Setup::STEP_DONE || isset($steps[$step]), 404);
        $this->setup()->open(request()->user());
        $currentStep = $step;
        $readOnly = !self::canEdit();
        $stepLabels = self::stepLabels();
        $nextUrl = 'livehand/seo/setup/'.$this->nextStep($step, $steps);
        $variables = match ($step) {
            Setup::STEP_IMPORT => ['sources' => $this->setup()->importSources()],
            Setup::STEP_DOCTOR => [
                'summary' => app(Doctor::class)->summary(),
                'running' => app(Doctor::class)->isRunning(),
                'baseUrl' => app(Sites::class)->getPrimarySite()->getBaseUrl(),
            ],
            Setup::STEP_IDENTITY => $this->identityVariables($values, $errors),
            Setup::STEP_DEFAULTS => $this->defaultsVariables($values, $errors),
            Setup::STEP_CRAWLERS => $this->crawlerVariables(),
            Setup::STEP_FIELD => ['rows' => $this->setup()->seoFieldStatus(), 'existing' => $this->setup()->existingSeoField()],
            default => $this->doneVariables(),
        };
        $links = [];
        foreach (Navigation::items() as $item) {
            $links[basename($item->href)] = true;
        }
        return (new ScreenResponse())
            ->title(Text::t('Set up {name}', ['name' => Plugin::getInstance()->productName()]))
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->contentTemplate('livehand-seo/setup/_screen', $variables + compact('readOnly', 'currentStep', 'nextUrl', 'steps', 'stepLabels', 'links'))
            ->pageSidebarTemplate('livehand-seo/setup/_steps', compact('steps', 'stepLabels') + ['current' => $step]);
    }

    public function save(string $step)
    {
        $steps = $this->steps();
        abort_unless(self::canEdit() && isset($steps[$step]), 403);
        $failure = match ($step) {
            Setup::STEP_IDENTITY => $this->saveIdentity(),
            Setup::STEP_DEFAULTS => $this->saveDefaults(),
            Setup::STEP_CRAWLERS => $this->saveCrawlers(),
            Setup::STEP_FIELD => $this->saveField(),
            default => abort(404),
        };
        return $failure ?? $this->redirect('livehand/seo/setup/'.$this->nextStep($step, $steps));
    }

    public function close()
    {
        $this->steps();
        $this->setup()->close(request()->user());
        return $this->redirect('livehand');
    }

    private function setup(): Setup
    {
        return app(Setup::class);
    }

    private function saveIdentity(): ?CpScreenResponse
    {
        $posted = request()->input('identity');
        $posted = is_array($posted) ? $posted : [];
        // Only the fields this step shows are posted; clean those, keep the rest.
        $keys = array_flip(self::IDENTITY_KEYS);
        if (!is_array($posted['address'] ?? null)) {
            unset($keys['address']);
        }
        [$clean, $errors] = Identity::clean(array_intersect_key($posted, $keys));
        unset($errors['displayName']);

        $service = app(Identity::class);
        $group = $this->setup()->identityGroup();
        $config = array_diff_key($service->getConfig($group), $keys) + $clean;
        if (($clean['type'] ?? null) !== 'LocalBusiness') {
            unset($config['businessType'], $config['openingHours'], $config['priceRange'], $config['geo']);
        }
        if (!isset($config['displayName']) && count($config) > 1) {
            $errors['displayName'] = Text::t('Add a name, or clear the other fields to output no identity.');
        }

        if ($errors !== []) {
            $this->setFailFlash(Text::t('Couldn’t save the identity.'));

            return $this->step('identity', $posted, $errors);
        }

        $service->save($group, $config);
        $this->setup()->confirm(request()->user(), Setup::STEP_IDENTITY);
        $this->setSuccessFlash(Text::t('Identity saved.'));

        return null;
    }

    private function saveDefaults(): ?CpScreenResponse
    {
        $posted = request()->input('entryTypes');
        $posted = is_array($posted) ? $posted : [];
        $defaults = app(Defaults::class);
        $entries = app(\CraftCms\Cms\Entry\EntryTypes::class);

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
            $this->setFailFlash(Text::t('Couldn’t save the defaults.'));

            return $this->step('defaults', $posted, $errors);
        }

        foreach ($changes as $uid => $updated) {
            $defaults->saveEntryTypeDefaults($uid, $updated);
        }
        // Keeping the built-in defaults is a choice too: the step is done.
        $this->setup()->confirm(request()->user(), Setup::STEP_DEFAULTS);
        $this->setSuccessFlash($changes !== []
            ? Text::t('Defaults saved. Pages are being updated in the background.')
            : Text::t('Defaults kept.'));

        return null;
    }

    private function saveCrawlers(): null
    {
        $crawl = app(Crawl::class);
        $current = $crawl->policy();
        $preset = strval(request()->input('preset', ''));
        if ($preset !== 'custom' && !in_array($preset, CrawlPolicy::presetNames(), true)) {
            abort(400, 'Unknown preset');
        }
        // Content-Signal and hand-written rules are set on the full screen; keep them.
        $policy = $preset === 'custom' ? $current : CrawlPolicy::preset($preset, $current->contentSignal);
        $crawl->save($policy, $crawl->extraRules());
        $this->saveSearchSettings();
        $this->setup()->confirm(request()->user(), Setup::STEP_CRAWLERS);
        $this->setSuccessFlash(Text::t('Crawler policy saved.'));

        return null;
    }

    /**
     * The step's two plugin settings: large pictures in the results, and IndexNow, whose key is
     * made here so nobody has to know about it. Only admins change plugin settings, and none
     * that's in the config file.
     */
    private function saveSearchSettings(): void
    {
        ['largeImagePreviews' => $previews] = $settings = $this->searchSettings();
        $changes = [];
        if (!$previews['disabled'] && request()->has('largeImagePreviews') && request()->boolean('largeImagePreviews') !== $previews['on']) {
            $changes['largeImagePreviews'] = !$previews['on'];
        }
        // Not every edition has IndexNow.
        $indexNow = $settings['indexNow'] ?? null;
        if ($indexNow !== null && !$indexNow['disabled'] && !$indexNow['on'] && request()->boolean('indexNow')) {
            $changes['indexNowKey'] = IndexNow::generateKey();
        }
        if ($changes !== []) {
            app(Plugins::class)->savePluginSettings(Plugin::getInstance(), $changes);
        }
    }

    private function saveField(): ?CpScreenResponse
    {
        $ids = array_map('intval', array_filter((array)request()->input('entryTypeIds', []), 'is_numeric'));
        $entries = app(\CraftCms\Cms\Entry\EntryTypes::class);
        $chosen = array_values(array_filter(array_map(static fn(int $id): ?EntryType => $entries->getEntryTypeById($id), $ids)));
        if ($chosen === []) {
            // Nothing chosen: on to the next step.
            return null;
        }

        try {
            $added = $this->setup()->addSeoField($chosen);
        } catch (\RuntimeException $e) {
            $this->setFailFlash($e->getMessage());

            return $this->step(Setup::STEP_FIELD);
        }
        $this->setSuccessFlash(Text::t('{count, plural, =1{SEO field added to 1 entry type.} other{SEO field added to # entry types.}}', ['count' => $added]));

        return null;
    }

    public function preview()
    {
        abort_unless(Gate::allows(Plugin::PERMISSION_DEFAULTS), 403);
        $entryType = app(\CraftCms\Cms\Entry\EntryTypes::class)->getEntryTypeByUid(strval(request()->input('entryType')));
        if ($entryType === null) {
            abort(404);
        }
        $values = request()->input('values');
        $values = is_array($values) ? $values : [];
        $example = self::exampleEntry($entryType);

        return response()->json(['examples' => $this->examples($entryType, self::applyDefaults([], $values), $example)]);
    }

    private function identityVariables(?array $values, array $errors): array
    {
        $service = app(Identity::class);
        $group = $this->setup()->identityGroup();
        $config = $service->getConfig($group);
        $site = app(Sites::class)->getPrimarySite();
        $logo = $values !== null && is_array($values['logo'] ?? null) && ($id = reset($values['logo'])) !== false
            ? Asset::find()->id((int)$id)->site('*')->one()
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
            'otherGroups' => count(app(\CraftCms\Cms\Site\SiteGroups::class)->getAllGroups()) > 1,
        ];
    }

    /**
     * Every entry type with pages, by section.
     *
     * Where nobody has chosen anything yet, the fields that fit best are filled in. Saving
     * confirms them. Everywhere else they're only offered.
     */
    private function defaultsVariables(?array $values, array $errors): array
    {
        $defaults = app(Defaults::class);
        $site = app(Sites::class)->getPrimarySite();
        $siteDefaults = $defaults->effectiveSiteDefaults($site);
        $canSuggest = self::canEdit();
        $isOpen = $canSuggest && $values === null && !$this->setup()->isConfirmed(request()->user(), Setup::STEP_DEFAULTS);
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
     * What kind of page an entry type's might be, to ask about, while it has no content type. A
     * name proves nothing, so nothing is filled in. Products, events and such need their fields
     * chosen as well: for those it's a link to where that's done.
     *
     * @return ?array{type: string, text: string, help: ?string, url: ?string}
     */
    private static function typeQuestion(Section $section, EntryType $entryType): ?array
    {
        $defaults = app(Defaults::class);
        $type = Suggestions::pageType([$entryType->name, (string)$entryType->handle, $section->name, (string)$section->handle], $section->type === SectionType::Single);
        $siteType = $defaults->getSiteDefaults(app(Sites::class)->getPrimarySite()->uid)['schemaType'] ?? null;
        if ($type === null
            || $type->value === $siteType
            || ($defaults->getEntryTypeDefaults((string)$entryType->uid)['schemaType'] ?? '') !== ''
            || !Documents::hasStructuredData()
            || ($type->isEntity() && !Feature::ExtendedSchema->enabled())
        ) {
            return null;
        }
        $text = match ($type) {
            PageType::BlogPosting => Text::t('These are blog posts'),
            PageType::NewsArticle => Text::t('These are news articles'),
            PageType::Article => Text::t('These are articles'),
            PageType::AboutPage => Text::t('This page says who is behind the site'),
            PageType::ContactPage => Text::t('This is the contact page'),
            PageType::Product => Text::t('Are these products? Choose the fields with the price and stock, and search engines can show them.'),
            PageType::Event => Text::t('Are these events? Choose the fields with the date and place, and search engines can show them.'),
            PageType::Recipe => Text::t('Are these recipes? Choose the fields with the picture and times, and search engines can show them.'),
            PageType::JobPosting => Text::t('Are these jobs? Choose the fields with the date and place, and Google can list them in its job search.'),
            PageType::Course => Text::t('Are these courses? Choose the fields that describe them, and Google can list them as courses.'),
            default => null,
        };

        return $text === null ? null : [
            'type' => $type->value,
            'text' => $text,
            'help' => $type->isArticle() ? Text::t('Then their structured data says so. That can help Google show a better title, picture and date.') : null,
            'url' => $type->isEntity() ? 'livehand/seo/defaults/entry-types/'.$entryType->id : null,
        ];
    }

    private function crawlerVariables(): array
    {
        $crawl = app(Crawl::class);
        $policy = $crawl->policy();

        return [
            'presets' => CrawlPolicy::presetNames(),
            'current' => $policy->presetName() ?? 'custom',
            'physical' => $crawl->physicalFile() !== null,
            'enabled' => Plugin::settings()->robotsTxtEnabled,
            'searchSettings' => $this->searchSettings(),
        ];
    }

    /**
     * The plugin settings on the crawlers step: whether each is on, and whether it can be
     * changed here.
     *
     * @return array<string,array{on: bool, disabled: bool, inFile: bool}>
     */
    private function searchSettings(): array
    {
        $settings = Plugin::settings();
        $inFile = config('craft.livehand-seo', []);
        $canEdit = self::canEdit() && request()->user()->isAdmin();
        $state = static fn (bool $isOn, string $key): array => [
            'on' => $isOn,
            'inFile' => array_key_exists($key, $inFile),
            'disabled' => !$canEdit || array_key_exists($key, $inFile),
        ];

        return ['largeImagePreviews' => $state($settings->largeImagePreviews, 'largeImagePreviews')]
            + (Feature::IndexNow->enabled() ? ['indexNow' => $state($settings->indexNowKey !== '', 'indexNowKey')] : []);
    }

    /** What the site has now, counted, for the end of the setup. */
    private function doneVariables(): array
    {
        $settings = Plugin::settings();
        $findings = app(Findings::class);
        $isChecking = Feature::LocalChecks->enabled();
        $counts = $isChecking ? $findings->counts(null) : [];
        $questions = [];
        $canChoose = self::canEdit() && Gate::allows(Plugin::PERMISSION_DEFAULTS);
        foreach ($canChoose ? $this->setup()->pageTypes() : [] as ['section' => $section, 'entryType' => $entryType]) {
            $question = self::typeQuestion($section, $entryType);
            if ($question !== null && $question['url'] !== null) {
                $questions[] = $question + ['entryType' => $entryType];
            }
        }

        return [
            'access' => SearchAccess::note(),
            'pages' => $isChecking ? $findings->checkedCount() : 0,
            'withoutDescription' => $counts['description.missing'] ?? 0,
            'withoutImage' => $counts['social-image.missing'] ?? 0,
            'isUpdating' => CheckPages::isWaiting(),
            'hasStructuredData' => Documents::hasStructuredData(),
            'hasSitemap' => $settings->sitemapsEnabled && Feature::Sitemaps->enabled(),
            'hasRobotsTxt' => $settings->robotsTxtEnabled,
            'identity' => (new Documents())->identity(app(Sites::class)->getPrimarySite())?->name,
            'gaps' => app(Identity::class)->gaps(),
            'doctor' => Feature::Doctor->enabled() ? app(Doctor::class)->summary() : null,
            'questions' => $questions,
            'hasGetFound' => Feature::GetFound->enabled() && Gate::allows(Plugin::PERMISSION_DEFAULTS),
            'isLive' => SearchAccess::isProduction(),
        ];
    }

    private function examples(EntryType $entryType, array $values, ?Entry $example): array
    {
        if ($example === null) {
            return [];
        }
        $defaults = app(Defaults::class);
        $templates = array_merge($defaults->effectiveSiteDefaults($example->getSite()), array_filter($values, static fn($value): bool => is_string($value) && $value !== ''));

        return array_intersect_key($defaults->examples($templates, $example), array_flip(['title', 'description']));
    }

    private static function stepLabels(): array
    {
        return [
            Setup::STEP_IMPORT => Text::t('Import'),
            Setup::STEP_IDENTITY => Text::t('Identity'),
            Setup::STEP_DEFAULTS => Text::t('Page titles and descriptions'),
            Setup::STEP_FIELD => Text::t('Add the SEO field'),
            Setup::STEP_CRAWLERS => Text::t('Crawlers & AI'),
            Setup::STEP_DOCTOR => Text::t('Check the live site'),
            Setup::STEP_DONE => Text::t('Done'),
        ];
    }

    /**
     * Sets the step's keys from posted values: empty clears a key, so the entry type inherits it
     * again. The content type is only a question here, so no answer leaves it as it is.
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

    private static function exampleEntry(EntryType $entryType): ?Entry
    {
        $query = Entry::find()->typeId($entryType->id)->whereNotNull('elements_sites.uri')->orderByDesc('elements.dateUpdated');

        return DefaultsController::viewableExample((clone $query)->siteId(app(Sites::class)->getPrimarySite()->id)->one()
            ?? $query->site('*')->one());
    }

    /** The entry type's text fields, to insert in the title and description. A generated one is null, and always text. */
    private static function textFields(EntryType $entryType): array
    {
        return Defaults::fieldNames($entryType->getFieldLayout(), static fn (?FieldInterface $field): bool => $field === null
            || in_array(ContentUse::kind($field), [FieldUse::TEXT, FieldUse::RICH_TEXT], true));
    }

    private function nextStep(string $step, array $steps): string
    {
        $keys = array_keys($steps);
        $index = array_search($step, $keys, true);

        return $index !== false && isset($keys[$index + 1]) ? $keys[$index + 1] : Setup::STEP_DONE;
    }

    private static function canEdit(): bool
    {
        return app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges;
    }
}
