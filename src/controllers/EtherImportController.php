<?php

namespace livehand\seo\controllers;

use Craft;
use craft\helpers\Queue;
use craft\web\Controller;
use livehand\seo\Feature;
use livehand\seo\jobs\ImportEtherValues;
use livehand\seo\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * LiveHand → SEO defaults → Import from SEO by Ether: a preview of
 * everything the import would change, then the import. Admins only: it
 * changes project config (defaults, field layouts) and every page's SEO
 * field.
 */
class EtherImportController extends Controller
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
        $plugin = Plugin::getInstance();
        $import = $plugin->getEtherImport();
        if (!$import->hasData()) {
            return SeomaticImportController::nothingToImport($this, Craft::t('livehand-seo', 'Import from SEO by Ether'), Craft::t('livehand-seo', 'No SEO by Ether settings or fields were found on this site, so there’s nothing to import.'));
        }
        $preview = $import->preview();

        $canRun = Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
        $screen = $this->asCpScreen()
            ->title(Craft::t('livehand-seo', 'Import from SEO by Ether'))
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_DEFAULTS)
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->addCrumb(Craft::t('livehand-seo', 'SEO defaults'), 'livehand/seo/defaults')
            ->contentTemplate('livehand-seo/import/_ether', [
                'preview' => $preview,
                ...SeomaticImportController::defaultsRows($preview['defaults']),
                'notes' => $preview['defaults']->notes,
                'canRun' => $canRun,
                'etherActive' => $import->etherActive(),
                'redirectCount' => $plugin->getRedirectImports()->etherCount(),
                'previewPages' => $import::PREVIEW_PAGES,
            ]);
        // Run from the header, as the other imports are; where project config
        // can't change, the screen says so instead.
        if ($canRun) {
            $screen->action('livehand-seo/ether-import/run')->submitButtonLabel(Craft::t('livehand-seo', 'Run the import'))
                // Cmd/Ctrl+S mustn't run an import by habit.
                ->formAttributes(['data' => ['saveshortcut' => false]]);
        }

        return $screen;
    }

    /**
     * Saves the defaults, separator and sitemap URLs, adds the SEO field to
     * the layouts that have SEO by Ether's, and queues the page values.
     */
    public function actionRun(): Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(true);
        $import = Plugin::getInstance()->getEtherImport();
        if (!$import->hasData()) {
            throw new NotFoundHttpException('No SEO by Ether settings or fields were found.');
        }

        $problems = $import->applyDefaults($import->importer()->defaults());
        $layouts = $import->addFields();
        Queue::push(new ImportEtherValues());

        $message = Craft::t('livehand-seo', 'Imported SEO by Ether’s settings. Page values are being imported in the background.');
        if ($layouts !== []) {
            $message .= ' ' . Craft::t('livehand-seo', 'Added the SEO field to: {list}.', ['list' => implode(', ', $layouts)]);
        }
        if ($problems !== []) {
            $message .= ' ' . Craft::t('livehand-seo', '{count, plural, =1{1 value was} other{# values were}} left out because they aren’t valid: {list}.', [
                'count' => count($problems),
                'list' => implode('; ', array_map(static fn ($note): string => "{$note->where} · {$note->setting}", $problems)),
            ]);
        }
        $this->setSuccessFlash($message);

        return $this->redirect('livehand/seo/defaults');
    }
}
