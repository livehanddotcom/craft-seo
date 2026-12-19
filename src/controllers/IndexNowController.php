<?php

namespace livehand\seo\controllers;

use craft\web\Controller;
use livehand\seo\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The IndexNow key file, /{key}.txt in each site's folder: the search
 * engines read it to check the site sent the URLs. Only routed when a key
 * is set (see Plugin::siteUrlRules()).
 */
class IndexNowController extends Controller
{
    protected array|int|bool $allowAnonymous = true;

    public function actionKey(): Response
    {
        $key = Plugin::getInstance()->getIndexNow()->key();
        if ($key === null) {
            throw new NotFoundHttpException();
        }
        $response = $this->response;
        $response->format = Response::FORMAT_RAW;
        $response->getHeaders()->set('Content-Type', 'text/plain; charset=UTF-8');
        $response->data = $key;

        return $response;
    }
}
