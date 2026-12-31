<?php

namespace livehand\seo\controllers;

use Craft;
use craft\web\Controller;
use livehand\seo\Feature;
use livehand\seo\helpers\FindingText;
use livehand\seo\helpers\SearchAccess;
use livehand\seo\Plugin;
use livehand\seo\services\Doctor;
use livehand\seo\services\TemplatePages;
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
        $access = SearchAccess::note();
        $latest = $doctor->latest();
        $report = $latest !== null && Doctor::isAboutThisCopy($latest) ? $latest : null;
        if ($report !== null) {
            $report['sites'] = array_map(static function(array $site) use ($access): array {
                $site['targets'] = array_map(static function(array $target) use ($site, $access): array {
                    $target['findings'] = array_map([FindingText::class, 'present'], $target['findings'] ?? []);
                    if ($access !== null && ($target['kind'] ?? null) === Doctor::KIND_SEARCH) {
                        // Said at the top of the screen, as it is now.
                        $target['findings'] = array_map(static fn(array $finding): array => ['detail' => null] + $finding, $target['findings']);
                    }
                    $target['editUrl'] = self::editUrl($target, (int)$site['siteId']);

                    return $target;
                }, $site['targets'] ?? []);

                return $site;
            }, $report['sites'] ?? []);
        }

        return $this->renderTemplate('livehand-seo/doctor/_index', [
            'access' => $access,
            'report' => $report,
            // The database came from another copy of the site, with that copy's report.
            'otherCopy' => $latest !== null && $report === null ? [
                'url' => $latest['sites'][0]['baseUrl'] ?? '',
                'dateFinished' => $latest['dateFinished'] ?? null,
            ] : null,
            'running' => $doctor->isRunning(),
            // Server setup that makes verified-crawler checks unreliable (AI traffic points here).
            'proxyNotes' => Plugin::getInstance()->hasFeature(\livehand\seo\Feature::VerifiedBotLog) && Plugin::getInstance()->getBotVerification()->isEnabled()
                ? Plugin::getInstance()->getBotVerification()->proxyNotes() : [],
        ]);
    }

    /**
     * Where a checked page is edited.
     *
     * @param array<string, mixed> $target
     */
    private static function editUrl(array $target, int $siteId): ?string
    {
        if (isset($target['elementId'])) {
            return Craft::$app->getElements()->getElementById((int)$target['elementId'], null, $siteId)?->getCpEditUrl();
        }
        $page = isset($target['pageId']) && Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_PAGES)
            ? Plugin::getInstance()->getTemplatePages()->get((int)$target['pageId'])
            : null;

        return $page !== null ? TemplatePages::editUrl($page) : null;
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
