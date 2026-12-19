<?php

namespace livehand\seo\controllers;

use Craft;
use craft\web\Controller;
use livehand\seo\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use livehand\seo\helpers\Conditional;

/**
 * Public sitemap files for the current site:
 *
 *   /sitemap.xml                     the index
 *   /sitemaps/entries-blog-1.xml     one file per group and page
 *   /sitemaps/news.xml               Google News: recent articles of the news sections
 *
 * Served from stored rows and cached; see Sitemaps.
 */
class SitemapsController extends Controller
{
    protected array|int|bool $allowAnonymous = true;

    public function actionIndex(): Response
    {
        $site = Craft::$app->getSites()->getCurrentSite();

        return $this->xml(Plugin::getInstance()->getSitemaps()->indexXml($site));
    }

    public function actionFile(string $name, int $page): Response
    {
        $site = Craft::$app->getSites()->getCurrentSite();

        return $this->xml(Plugin::getInstance()->getSitemaps()->fileXml($site, $name, $page));
    }

    /** /sitemaps/custom-1.xml: the URLs set under LiveHand → Sitemaps, and those modules add. */
    public function actionCustom(int $page): Response
    {
        $site = Craft::$app->getSites()->getCurrentSite();

        return $this->xml(Plugin::getInstance()->getSitemaps()->customFileXml($site, $page));
    }

    /** /sitemaps/news.xml: articles of the news sections from the last two days. */
    public function actionNews(): Response
    {
        $site = Craft::$app->getSites()->getCurrentSite();

        return $this->xml(Plugin::getInstance()->getNewsSitemap()->xml($site));
    }

    private function xml(?string $xml): Response
    {
        if ($xml === null || !Plugin::getInstance()->getSettings()->sitemapsEnabled) {
            throw new NotFoundHttpException();
        }

        $response = $this->response;
        $response->format = Response::FORMAT_RAW;
        $response->getHeaders()
            ->set('Content-Type', 'application/xml; charset=UTF-8')
            // Sitemaps are for crawlers, not search results.
            ->set('X-Robots-Tag', 'noindex');
        Conditional::send($response, $xml);

        return $response;
    }
}
