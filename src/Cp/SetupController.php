<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Section\Data\Section;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Engine\Crawl\CrawlPolicy;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\Defaults;

final class SetupController extends Screen
{
    private const DEFAULT_KEYS = ['title', 'description', 'ogImageField'];
    private const IDENTITY_KEYS = ['type', 'displayName', 'logo', 'sameAs'];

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
        $currentStep = $step;
        $readOnly = !self::canEdit();
        $stepLabels = self::stepLabels();
        $nextUrl = 'livehand/seo/setup/'.$this->nextStep($step, $steps);
        $variables = match ($step) {
            Setup::STEP_IMPORT => ['sources' => $this->setup()->importSources()],
            Setup::STEP_DOCTOR => [
                'summary'=>app(\LiveHand\Seo\Background\Doctor::class)->summary(),
                'running'=>app(\LiveHand\Seo\Background\Doctor::class)->isRunning(),
                'baseUrl'=>app(\CraftCms\Cms\Site\Sites::class)->getPrimarySite()->getBaseUrl(),
            ],
            Setup::STEP_IDENTITY => $this->identityVariables($values, $errors),
            Setup::STEP_DEFAULTS => $this->defaultsVariables($values, $errors),
            Setup::STEP_CRAWLERS => $this->crawlerVariables(),
            Setup::STEP_FIELD => ['rows' => $this->setup()->seoFieldStatus(), 'existing' => $this->setup()->existingSeoField()],
            default => [],
        };
        $links = [];
        foreach (Navigation::items() as $item) {
            $links[basename($item->href)] = true;
        }
        return (new ScreenResponse())
            ->title(Text::t('Set up {name}', ['name' => Plugin::getInstance()->productName()]))
            ->selectedSubnavItem('seo-setup')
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
        [$clean, $errors] = Identity::clean(array_intersect_key($posted, array_flip(self::IDENTITY_KEYS)));
        unset($errors['displayName']);

        $service = app(Identity::class);
        $group = $this->setup()->identityGroup();
        $config = array_diff_key($service->getConfig($group), array_flip(self::IDENTITY_KEYS)) + $clean;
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
        $this->setup()->confirm(request()->user(), Setup::STEP_CRAWLERS);
        $this->setSuccessFlash(Text::t('Crawler policy saved.'));

        return null;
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
        $site = app(\CraftCms\Cms\Site\Sites::class)->getPrimarySite();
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

    private function defaultsVariables(?array $values, array $errors): array
    {
        $defaults = app(Defaults::class);
        $site = app(\CraftCms\Cms\Site\Sites::class)->getPrimarySite();
        $siteDefaults = $defaults->effectiveSiteDefaults($site);
        $rows = [];
        $seen = [];
        foreach (app(\CraftCms\Cms\Section\Sections::class)->getAllSections() as $section) {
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

    private function crawlerVariables(): array
    {
        $crawl = app(Crawl::class);
        $policy = $crawl->policy();

        return [
            'presets' => CrawlPolicy::presetNames(),
            'current' => $policy->presetName() ?? 'custom',
            'physical' => $crawl->physicalFile() !== null,
            'enabled' => Plugin::settings()->robotsTxtEnabled,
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
            Setup::STEP_DOCTOR => Text::t('Run the Doctor'),
            Setup::STEP_DONE => Text::t('Done'),
        ];
    }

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

    private static function exampleEntry(EntryType $entryType): ?Entry
    {
        $query = Entry::find()->typeId($entryType->id)->whereNotNull('elements_sites.uri')->orderByDesc('elements.dateUpdated');

        return DefaultsController::viewableExample((clone $query)->siteId(app(\CraftCms\Cms\Site\Sites::class)->getPrimarySite()->id)->one()
            ?? $query->site('*')->one());
    }

    private static function textFields(EntryType $entryType): array
    {
        return Defaults::fieldNames($entryType->getFieldLayout(), static fn (?FieldInterface $field) => $field === null
            || $field instanceof PlainText || $field::class === 'CraftCms\\Ckeditor\\Field');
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
