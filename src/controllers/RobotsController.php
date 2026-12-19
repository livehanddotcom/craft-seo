<?php

namespace livehand\seo\controllers;

use Craft;
use craft\web\Controller;
use livehand\seo\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * /robots.txt, built from the crawler and AI policy (see Crawl).
 */
class RobotsController extends Controller
{
    protected array|int|bool $allowAnonymous = true;

    public function actionIndex(): Response
    {
        // Crawlers only read robots.txt at the root of a host. A site at
        // /de/ also matches this route as /de/robots.txt; that isn't a
        // robots.txt, so it's a 404.
        if ($this->request->getFullPath() !== 'robots.txt' || !Plugin::getInstance()->getSettings()->robotsTxtEnabled) {
            throw new NotFoundHttpException();
        }

        $site = Craft::$app->getSites()->getCurrentSite();
        $response = $this->response;
        $response->format = Response::FORMAT_RAW;
        $response->getHeaders()->set('Content-Type', 'text/plain; charset=UTF-8');
        $response->data = Plugin::getInstance()->getCrawl()->robotsTxt($site);

        return $response;
    }
}
