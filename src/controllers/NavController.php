<?php

namespace livehand\seo\controllers;

use craft\web\Controller;
use livehand\seo\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * The shared "LiveHand" landing page (the nav item and the breadcrumb):
 * opens the first of this plugin's screens the user may see, so people
 * who can manage redirects but not the defaults don't land on a 403.
 */
class NavController extends Controller
{
    public function actionIndex(): Response
    {
        $this->requireCpRequest();
        foreach (Plugin::getInstance()->cpNavItems() as $item) {
            return $this->redirect($item['url']);
        }

        throw new ForbiddenHttpException('You don’t have access to any ' . Plugin::getInstance()->cpName() . ' screens.');
    }
}
