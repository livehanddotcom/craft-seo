<?php

namespace livehand\seo\controllers;

use Craft;
use craft\web\Controller;
use livehand\seo\engine\SiteFiles\SiteFile;
use livehand\seo\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The public site files, at the root of the current site's host:
 *
 *   /ads.txt, /app-ads.txt, /humans.txt
 *   /.well-known/security.txt, and /security.txt redirecting there (RFC 9116 §3)
 *
 * Entered under LiveHand → Site files; see SiteFiles.
 */
class SiteFileController extends Controller
{
    protected array|int|bool $allowAnonymous = true;

    public function actionAds(): Response
    {
        return $this->serve(SiteFile::Ads);
    }

    public function actionAppAds(): Response
    {
        return $this->serve(SiteFile::AppAds);
    }

    public function actionHumans(): Response
    {
        return $this->serve(SiteFile::Humans);
    }

    public function actionSecurity(): Response
    {
        return $this->serve(SiteFile::Security);
    }

    /** /security.txt, the legacy location: a redirect to the one under /.well-known/. */
    public function actionLegacySecurity(): Response
    {
        $siteFiles = Plugin::getInstance()->getSiteFiles();
        $site = Craft::$app->getSites()->getCurrentSite();
        if ($this->request->getFullPath() !== 'security.txt' || !$siteFiles->available() || $siteFiles->text($site, SiteFile::Security) === null) {
            throw new NotFoundHttpException();
        }

        return $this->redirect($siteFiles->url($site, SiteFile::Security), 301);
    }

    private function serve(SiteFile $file): Response
    {
        $siteFiles = Plugin::getInstance()->getSiteFiles();
        $site = Craft::$app->getSites()->getCurrentSite();
        // Only at the root of a host: a site at /de/ also matches
        // /de/ads.txt, which no crawler reads.
        if ($this->request->getFullPath() !== $file->path() || !$siteFiles->available()) {
            throw new NotFoundHttpException();
        }
        $text = $siteFiles->text($site, $file) ?? throw new NotFoundHttpException();

        $response = $this->response;
        $response->format = Response::FORMAT_RAW;
        $response->getHeaders()->set('Content-Type', 'text/plain; charset=UTF-8');
        $response->data = $text;

        return $response;
    }
}
