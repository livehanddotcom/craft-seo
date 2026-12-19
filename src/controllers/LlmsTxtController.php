<?php

namespace livehand\seo\controllers;

use Craft;
use craft\models\Site;
use craft\web\Controller;
use livehand\seo\Feature;
use livehand\seo\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use livehand\seo\helpers\Conditional;

/**
 * /llms.txt and /llms-full.txt for each site, at the site's own address (see Llms).
 */
class LlmsTxtController extends Controller
{
    protected array|int|bool $allowAnonymous = true;

    public function actionIndex(): Response
    {
        $site = $this->site(Feature::LlmsTxt);

        return $this->text(Plugin::getInstance()->getLlms()->llmsTxt($site));
    }

    /** /llms-full.txt: every page llms.txt lists, in full. */
    public function actionFull(): Response
    {
        $site = $this->site(Feature::LlmsFullTxt);
        if (!Plugin::getInstance()->getLlms()->isFullServing($site)) {
            throw new NotFoundHttpException();
        }

        $text = Plugin::getInstance()->getLlms()->llmsFullTxt($site);
        if ($text === '') {
            // Not an empty file: a crawler or CDN would keep that as the answer.
            $response = $this->response;
            $response->format = Response::FORMAT_RAW;
            $response->setStatusCode(503);
            $response->getHeaders()
                ->set('Content-Type', 'text/plain; charset=UTF-8')
                ->set('X-Robots-Tag', 'noindex')
                ->set('Cache-Control', 'no-store')
                ->set('Retry-After', '60');
            $response->data = "This file is being updated. Try again in a minute.\n";

            return $response;
        }

        return $this->text($text);
    }

    private function site(Feature $feature): Site
    {
        $plugin = Plugin::getInstance();
        $site = Craft::$app->getSites()->getCurrentSite();
        if (!$plugin->getSettings()->llmsTxtEnabled || !$plugin->hasFeature(Feature::LlmsTxt) || !$plugin->hasFeature($feature) || !$site->hasUrls) {
            throw new NotFoundHttpException();
        }

        return $site;
    }

    private function text(string $text): Response
    {
        $response = $this->response;
        $response->format = Response::FORMAT_RAW;
        $response->getHeaders()
            ->set('Content-Type', 'text/plain; charset=UTF-8')
            // For AI tools, not a page to show in search results.
            ->set('X-Robots-Tag', 'noindex');
        Conditional::send($response, $text);

        return $response;
    }
}
