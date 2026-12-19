<?php

namespace livehand\seo\controllers;

use Craft;
use craft\web\Controller;
use livehand\seo\Feature;
use livehand\seo\helpers\FindingText;
use livehand\seo\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * LiveHand → Doctor: the live site as a crawler fetches it, checked
 * against what the plugin outputs. Runs in the queue; this screen shows
 * the latest report and starts a new run.
 */
class DoctorController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Plugin::PERMISSION_ISSUES);
        if (!Plugin::getInstance()->hasFeature(Feature::Doctor)) {
            throw new ForbiddenHttpException('The Doctor isn’t included in this edition.');
        }

        return true;
    }

    public function actionIndex(): Response
    {
        $doctor = Plugin::getInstance()->getDoctor();
        $report = $doctor->latest();
        if ($report !== null) {
            $report['sites'] = array_map(static function(array $site): array {
                $site['targets'] = array_map(static function(array $target) use ($site): array {
                    $target['findings'] = array_map([FindingText::class, 'present'], $target['findings'] ?? []);
                    $element = isset($target['elementId']) ? Craft::$app->getElements()->getElementById((int)$target['elementId'], null, (int)$site['siteId']) : null;
                    $target['editUrl'] = $element?->getCpEditUrl();

                    return $target;
                }, $site['targets'] ?? []);

                return $site;
            }, $report['sites'] ?? []);
        }

        return $this->renderTemplate('livehand-seo/doctor/_index', [
            'report' => $report,
            'running' => $doctor->isRunning(),
            // Server setup that makes verified-crawler checks unreliable (AI traffic points here).
            'proxyNotes' => Plugin::getInstance()->hasFeature(\livehand\seo\Feature::VerifiedBotLog) && Plugin::getInstance()->getBotVerification()->isEnabled()
                ? Plugin::getInstance()->getBotVerification()->proxyNotes() : [],
        ]);
    }

    public function actionRun(): ?Response
    {
        $this->requirePostRequest();
        if (Plugin::getInstance()->getDoctor()->start()) {
            $this->setSuccessFlash(Craft::t('livehand-seo', 'Checking the live site…'));
        } else {
            $this->setFailFlash(Craft::t('livehand-seo', 'A check is already running.'));
        }

        return $this->redirectToPostedUrl();
    }

    /** For the screen to know when a run has finished. */
    public function actionStatus(): Response
    {
        $this->requireAcceptsJson();

        return $this->asJson(['running' => Plugin::getInstance()->getDoctor()->isRunning()]);
    }
}
