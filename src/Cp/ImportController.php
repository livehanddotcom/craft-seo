<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\Section\Sections;
use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\Queue;
use LiveHand\Seo\Engine\Import\Seomatic\DefaultsImport;
use LiveHand\Seo\Import\EtherImport;
use LiveHand\Seo\Import\ImportValues;
use LiveHand\Seo\Import\SeomateImport;
use LiveHand\Seo\Import\SeomaticImport;
use LiveHand\Seo\Publishing\Defaults;

final class ImportController extends Screen
{
    public const SOURCES = [
        'seomatic' => SeomaticImport::class,
        'ether' => EtherImport::class,
        'seomate' => SeomateImport::class,
    ];

    private function source(string $source): SeomaticImport|EtherImport|SeomateImport
    {
        abort_unless(request()->user()->isAdmin(), 403);
        abort_unless(isset(self::SOURCES[$source]), 404);
        return app(self::SOURCES[$source]);
    }

    public function index(string $source)
    {
        $import = $this->source($source);
        $screen = $this->screen('defaults', Text::t('Import from {source}', ['source' => $import::SOURCE_NAME]))
            ->addCrumb(Text::t('SEO defaults'), 'livehand/seo/defaults');
        if (!$import->hasData()) {
            return $screen->contentTemplate('livehand-seo/import/_nothing', [
                'message' => Text::t('No settings from {source} were found on this site.', ['source' => $import::SOURCE_NAME]),
            ])->toResponse(request())->setStatusCode(404);
        }
        $preview = $import->preview();
        $defaults = $preview['defaults'];
        $byUid = app(Sites::class)->getAllSites(true)->keyBy('uid');
        $groups = $byUid->mapWithKeys(static fn ($site) => [$site->getGroup()->uid => $site->getGroup()->name]);
        $identities = [];
        foreach ($defaults->identities as $uid => $config) {
            $identities[] = ['group' => $groups[$uid] ?? $uid, 'config' => $config];
        }
        return $screen->contentTemplate('livehand-seo/import/_'.$source, [
            'preview' => $preview,
            ...self::defaultsRows($defaults),
            'notes' => $defaults->notes,
            'identities' => $identities,
            'canRun' => app(GeneralConfig::class)->allowAdminChanges,
            'seomaticActive' => $import instanceof SeomaticImport && $import->seomaticActive(),
            'etherActive' => $import instanceof EtherImport && $import->etherActive(),
            'seomateActive' => $import instanceof SeomateImport && $import->seomateActive(),
            'retourCount' => app(RedirectImports::class)->retourCount(),
            'redirectCount' => app(RedirectImports::class)->etherCount(),
            'previewPages' => $import::PREVIEW_PAGES,
            'siteMap' => $byUid->all(),
            'sectionNames' => app(Sections::class)->getAllSections()->pluck('name', 'id')->all(),
            'siteFilesService' => app(SiteFiles::class),
        ]);
    }

    public function run(string $source)
    {
        abort_unless(app(GeneralConfig::class)->allowAdminChanges, 403);
        $import = $this->source($source);
        abort_unless($import->hasData(), 404);
        $defaults = $import->defaults();
        $problems = $import->applyDefaults($defaults);
        $message = Text::t('Imported settings from {source}.', ['source' => $import::SOURCE_NAME]);
        if (!$import instanceof SeomateImport) {
            $layouts = $import->addFields();
            Queue::push(new ImportValues($source, (int)request()->user()->id));
            $message .= ' '.Text::t('Page values are being imported in the background.');
            if ($layouts !== []) {
                $message .= ' '.Text::t('Added the SEO field to: {list}.', ['list' => implode(', ', $layouts)]);
            }
        }
        if ($problems) {
            $message .= ' '.Text::t('Left out: {list}.', [
                'list' => implode('; ', array_map(static fn ($note): string => "{$note->where} · {$note->setting}", $problems)),
            ]);
        }
        if ($defaults->trackingScripts) {
            $message .= ' '.Text::t('Add the tracking scripts listed on the import page to your templates before uninstalling SEOmatic.');
        }
        $this->setSuccessFlash($message);
        return $this->redirect('livehand/seo/defaults');
    }

    public static function defaultsRows(DefaultsImport $import): array
    {
        $defaults = app(Defaults::class);
        $rows = ['sites' => [], 'entryTypes' => []];
        foreach ($import->sites as $uid => $values) {
            $site = app(Sites::class)->getAllSites(true)->firstWhere('uid', $uid);
            if ($site !== null) {
                $rows['sites'][] = self::row($site->getName(), $values, $defaults->getSiteDefaults($uid));
            }
        }
        foreach ($import->entryTypes as $uid => $values) {
            $entryType = app(EntryTypes::class)->getEntryTypeByUid($uid);
            if ($entryType !== null) {
                $rows['entryTypes'][] = self::row($entryType->getUiLabel(), $values, $defaults->getEntryTypeDefaults($uid));
            }
        }
        return $rows;
    }

    /**
     * One table of the preview: what would be imported, and what's set now.
     * Images are shown by file name (the import has asset IDs, the defaults UIDs).
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $current
     * @return array{label: string, values: array<string, mixed>, current: array<string, mixed>}
     */
    public static function row(string $label, array $values, array $current): array
    {
        $show = static function (array $values): array {
            if (is_scalar($values['ogImage'] ?? null)) {
                $ref = (string)$values['ogImage'];
                $values['ogImage'] = (ctype_digit($ref) ? Asset::find()->id((int)$ref) : Asset::find()->uid($ref))->status(null)->one()->filename ?? $ref;
            }
            // Verification codes: one row per service.
            if (is_array($values[Defaults::VERIFICATION] ?? null)) {
                foreach ($values[Defaults::VERIFICATION] as $service => $code) {
                    $values[Defaults::VERIFICATION . '.' . $service] = $code;
                }
                unset($values[Defaults::VERIFICATION]);
            }

            return $values;
        };

        return ['label' => $label, 'values' => $show($values), 'current' => $show($current)];
    }
}
