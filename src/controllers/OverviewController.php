<?php

namespace livehand\seo\controllers;

use Craft;
use craft\web\Controller;
use livehand\seo\engine\Setup\GetFound as Steps;
use livehand\seo\helpers\Input;
use livehand\seo\helpers\SearchAccess;
use livehand\seo\Plugin;
use livehand\seo\services\Overview;
use livehand\seo\widgets\OverviewWidget;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * LiveHand → Overview: the one thing to do next, the state of each area at a
 * glance with links to the screens that have the details, and what the
 * site's owner does elsewhere to get found. Also adds the "SEO overview"
 * widget to the current user's dashboard when they ask.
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
        // Opened on purpose: worth fresh numbers (the widget uses the cached ones).
        ['cards' => $cards, 'next' => $next, 'getFound' => $getFound] = Plugin::getInstance()->getOverview()->state(null, true);
        $access = SearchAccess::note();

        return $this->renderTemplate('livehand-seo/overview/_index', [
            'cards' => $cards,
            'next' => $next,
            'access' => $access,
            'summary' => Overview::summary($cards, $access),
            'getFound' => $getFound,
            'hasWidget' => OverviewWidget::isOnDashboard(),
            'canAddWidget' => OverviewWidget::isSelectable(),
        ]);
    }

    /** Marks a step on the "Get found" list as done, or as not done yet. */
    public function actionMark(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_DEFAULTS);
        $getFound = Plugin::getInstance()->getGetFound();
        $host = Input::text($this->request->getRequiredBodyParam('host'));
        $step = Input::text($this->request->getRequiredBodyParam('step'));
        // The step may just have left the list: AI crawlers can come back at any time.
        if (!isset($getFound->lists()[$host]) || !Steps::has($step)) {
            throw new BadRequestHttpException('Unknown host or step');
        }
        $isDone = (bool)$this->request->getBodyParam('done');
        $getFound->mark($host, $step, $isDone);
        $this->setSuccessFlash($isDone ? Craft::t('livehand-seo', 'Marked as done.') : Craft::t('livehand-seo', 'Back on the list.'));

        return $this->redirectToPostedUrl();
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
