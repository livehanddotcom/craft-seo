<?php

namespace livehand\seo\controllers;

use Craft;
use craft\helpers\Queue;
use craft\web\Controller;
use livehand\seo\engine\Import\Seomatic\DefaultsImport;
use livehand\seo\Feature;
use livehand\seo\jobs\ImportSeomaticValues;
use livehand\seo\helpers\Assets;
use livehand\seo\helpers\Commerce;
use livehand\seo\helpers\Sites;
use livehand\seo\Plugin;
use livehand\seo\services\Defaults;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * LiveHand → SEO defaults → Import from SEOmatic: a preview of everything
 * the import would change, then the import. Admins only: it changes
 * project config (defaults, identity, field layouts) and every page's SEO
 * field.
 */
class SeomaticImportController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        if (!Plugin::getInstance()->hasFeature(Feature::Importers)) {
            throw new ForbiddenHttpException('Importers aren’t part of this edition.');
        }
        $this->requireAdmin(false);

        return true;
    }

    public function actionIndex(): Response
    {
        $import = Plugin::getInstance()->getSeomaticImport();
        if (!$import->hasData()) {
            return self::nothingToImport($this, Craft::t('livehand-seo', 'Import from SEOmatic'), Craft::t('livehand-seo', 'No SEOmatic settings were found on this site, so there’s nothing to import.'));
        }
        $preview = $import->preview();
        $identities = [];
        foreach ($preview['defaults']->identities as $groupUid => $config) {
            $group = Craft::$app->getSites()->getGroupByUid($groupUid);
            $identities[] = ['group' => $group?->getName() ?? $groupUid, 'config' => $config];
        }

        $canRun = Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
        $screen = $this->asCpScreen()
            ->title(Craft::t('livehand-seo', 'Import from SEOmatic'))
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_DEFAULTS)
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->addCrumb(Craft::t('livehand-seo', 'SEO defaults'), 'livehand/seo/defaults')
            ->contentTemplate('livehand-seo/import/_seomatic', [
                'preview' => $preview,
                ...self::defaultsRows($preview['defaults']),
                'identities' => $identities,
                'notes' => $preview['defaults']->notes,
                'canRun' => $canRun,
                'seomaticActive' => $import->seomaticActive(),
                'retourCount' => Plugin::getInstance()->getRedirectImports()->retourCount(),
                'previewPages' => $import::PREVIEW_PAGES,
            ]);
        // Run from the header, as the other imports are; where project config
        // can't change, the screen says so instead.
        if ($canRun) {
            $screen->action('livehand-seo/seomatic-import/run')->submitButtonLabel(Craft::t('livehand-seo', 'Run the import'))
                // Cmd/Ctrl+S mustn't run an import by habit.
                ->formAttributes(['data' => ['saveshortcut' => false]]);
        }

        return $screen;
    }

    /**
     * The screen for an import page opened with nothing to import (a
     * bookmark, or a visit after the other plugin was removed): a notice in
     * the control panel, not an error page. Still a 404 for scripts.
     */
    public static function nothingToImport(Controller $controller, string $title, string $message): Response
    {
        $controller->response->setStatusCode(404);

        return $controller->asCpScreen()
            ->title($title)
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_DEFAULTS)
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->addCrumb(Craft::t('livehand-seo', 'SEO defaults'), 'livehand/seo/defaults')
            ->contentTemplate('livehand-seo/import/_nothing', ['message' => $message]);
    }

    /**
     * The preview's tables of defaults: what would be imported for each
     * site, entry type, category group and product type, and what's set now.
     *
     * @return array{sites: list<array{label: string, values: array<string, mixed>, current: array<string, mixed>}>, entryTypes: list<array{label: string, values: array<string, mixed>, current: array<string, mixed>}>, categoryGroups: list<array{label: string, values: array<string, mixed>, current: array<string, mixed>}>, productTypes: list<array{label: string, values: array<string, mixed>, current: array<string, mixed>}>}
     */
    public static function defaultsRows(DefaultsImport $import): array
    {
        $defaults = Plugin::getInstance()->getDefaults();
        $rows = ['sites' => [], 'entryTypes' => [], 'categoryGroups' => [], 'productTypes' => []];
        foreach ($import->sites as $uid => $values) {
            $site = Sites::byUid($uid);
            if ($site !== null) {
                $rows['sites'][] = self::row($site->getName(), $values, $defaults->getSiteDefaults($uid));
            }
        }
        foreach ($import->entryTypes as $uid => $values) {
            $entryType = Craft::$app->getEntries()->getEntryTypeByUid($uid);
            if ($entryType !== null) {
                $rows['entryTypes'][] = self::row($entryType->getUiLabel(), $values, $defaults->getEntryTypeDefaults($uid));
            }
        }
        foreach ($import->categoryGroups as $uid => $values) {
            $group = Craft::$app->getCategories()->getGroupByUid($uid);
            if ($group !== null) {
                $rows['categoryGroups'][] = self::row($group->name, $values, $defaults->getCategoryGroupDefaults($uid));
            }
        }
        foreach ($import->productTypes as $uid => $values) {
            $productType = Commerce::productTypeByUid($uid);
            if ($productType !== null) {
                $rows['productTypes'][] = self::row((string)$productType->name, $values, $defaults->getProductTypeDefaults($uid));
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
                $values['ogImage'] = Assets::find(ctype_digit($ref) ? (int)$ref : $ref)?->filename ?? $ref;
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

    /**
     * Saves the defaults, identity and separator, adds the SEO field to the
     * layouts that have SEOmatic's, and queues the page values.
     */
    public function actionRun(): Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(true);
        $import = Plugin::getInstance()->getSeomaticImport();
        if (!$import->hasData()) {
            throw new NotFoundHttpException('No SEOmatic settings were found.');
        }

        $defaults = $import->importer()->defaults();
        $problems = $import->applyDefaults($defaults);
        $layouts = $import->addFields();
        Queue::push(new ImportSeomaticValues());

        $message = Craft::t('livehand-seo', 'Imported SEOmatic’s settings. Page values are being imported in the background.');
        if ($layouts !== []) {
            $message .= ' ' . Craft::t('livehand-seo', 'Added the SEO field to: {list}.', ['list' => implode(', ', $layouts)]);
        }
        if ($problems !== []) {
            $message .= ' ' . Craft::t('livehand-seo', '{count, plural, =1{1 value was} other{# values were}} left out because they aren’t valid: {list}.', [
                'count' => count($problems),
                'list' => implode('; ', array_map(static fn ($note): string => "{$note->where} · {$note->setting}", $problems)),
            ]);
        }
        $scripts = count($defaults->trackingScripts);
        if ($scripts > 0) {
            $message .= ' ' . Craft::t('livehand-seo', 'SEOmatic adds {count, plural, =1{a tracking script} other{# tracking scripts}} that LiveHand SEO doesn’t: add {count, plural, =1{it} other{them}} to your templates (see the import page) before uninstalling SEOmatic.', ['count' => $scripts]);
        }
        $this->setSuccessFlash($message);

        return $this->redirect('livehand/seo/defaults');
    }
}
