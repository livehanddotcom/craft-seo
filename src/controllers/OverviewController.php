<?php

namespace livehand\seo\controllers;

use Craft;
use craft\web\Controller;
use livehand\seo\helpers\SearchAccess;
use livehand\seo\Plugin;
use livehand\seo\services\Overview;
use livehand\seo\widgets\OverviewWidget;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * LiveHand → Overview: the state of each area at a glance, with links to
 * the screens that have the details. Also adds the "SEO overview" widget
 * to the current user's dashboard when they ask.
 */
class OverviewController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requireCpRequest();
        $user = Craft::$app->getUser()->getIdentity();
        if ($user === null || !Overview::canView($user)) {
            throw new ForbiddenHttpException('You don’t have access to the overview.');
        }

        return true;
    }

    public function actionIndex(): Response
    {
        $overview = Plugin::getInstance()->getOverview();
        // Opened on purpose: worth fresh numbers (the widget uses the cached ones).
        $cards = $overview->cards(null, true);
        $access = SearchAccess::note();

        return $this->renderTemplate('livehand-seo/overview/_index', [
            'cards' => $cards,
            'access' => $access,
            'summary' => Overview::summary($cards, $access),
            'hasWidget' => OverviewWidget::isOnDashboard(),
            'canAddWidget' => OverviewWidget::isSelectable(),
        ]);
    }

    /** Adds the "SEO overview" widget to the current user's dashboard, once. */
    public function actionAddWidget(): Response
    {
        $this->requirePostRequest();
        if (!OverviewWidget::isSelectable()) {
            throw new ForbiddenHttpException('You can’t add that widget.');
        }
        if (!OverviewWidget::isOnDashboard()) {
            $dashboard = Craft::$app->getDashboard();
            $dashboard->saveWidget($dashboard->createWidget(['type' => OverviewWidget::class]));
        }
        $this->setSuccessFlash(Craft::t('livehand-seo', 'Added the SEO overview to your dashboard.'));

        return $this->redirectToPostedUrl(null, 'dashboard');
    }
}
