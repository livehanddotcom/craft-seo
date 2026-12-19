<?php

namespace livehand\seo\controllers;

use Craft;
use craft\web\Controller;
use livehand\seo\Feature;
use livehand\seo\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * LiveHand → SEO defaults → Import from SEOMate: a preview of the defaults
 * SEOMate's config gives, then the import. Admins only: it changes
 * project config.
 */
class SeomateImportController extends Controller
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
        $import = Plugin::getInstance()->getSeomateImport();
        if (!$import->hasData()) {
            return SeomaticImportController::nothingToImport($this, Craft::t('livehand-seo', 'Import from SEOMate'), Craft::t('livehand-seo', 'No SEOMate config was found on this site, so there’s nothing to import.'));
        }
        $preview = $import->preview();

        $canRun = Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
        $screen = $this->asCpScreen()
            ->title(Craft::t('livehand-seo', 'Import from SEOMate'))
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_DEFAULTS)
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->addCrumb(Craft::t('livehand-seo', 'SEO defaults'), 'livehand/seo/defaults')
            ->contentTemplate('livehand-seo/import/_seomate', [
                'preview' => $preview,
                ...SeomaticImportController::defaultsRows($preview['defaults']),
                'notes' => $preview['defaults']->notes,
                'canRun' => $canRun,
                'seomateActive' => $import->seomateActive(),
            ]);
        // Run from the header, as the other imports are; where project config
        // can't change, the screen says so instead.
        if ($canRun) {
            $screen->action('livehand-seo/seomate-import/run')->submitButtonLabel(Craft::t('livehand-seo', 'Run the import'))
                // Cmd/Ctrl+S mustn't run an import by habit.
                ->formAttributes(['data' => ['saveshortcut' => false]]);
        }

        return $screen;
    }

    /** Saves the defaults, separator and sitemap URLs. */
    public function actionRun(): Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(true);
        $import = Plugin::getInstance()->getSeomateImport();
        if (!$import->hasData()) {
            throw new NotFoundHttpException('No SEOMate config was found.');
        }

        $problems = $import->run()['notes'];
        $message = Craft::t('livehand-seo', 'Imported SEOMate’s config as SEO defaults.');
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
