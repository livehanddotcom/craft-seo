<?php

namespace livehand\seo\controllers;

use Craft;
use livehand\seo\helpers\Input;
use craft\web\Controller;
use livehand\seo\engine\Crawl\BotPurpose;
use livehand\seo\engine\Crawl\CrawlerSilence;
use livehand\seo\Feature;
use livehand\seo\Plugin;
use livehand\seo\services\AiTraffic;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * LiveHand → AI traffic: requests from known crawlers and visits referred
 * by AI assistants, for the last 7 or 30 days against the period before.
 */
class AiTrafficController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Plugin::PERMISSION_TRAFFIC);
        if (!Plugin::getInstance()->hasFeature(Feature::BotAnalytics)) {
            throw new ForbiddenHttpException('AI traffic isn’t included in this edition.');
        }

        return true;
    }

    public function actionIndex(): Response
    {
        $sites = Craft::$app->getSites();
        // Not "site": Craft adds that to every CP URL, which would make
        // "All sites" impossible to link to.
        $siteHandle = Input::text($this->request->getQueryParam('forSite', ''));
        $site = $siteHandle !== '' ? $sites->getSiteByHandle($siteHandle) : null;
        $days = (int)$this->request->getQueryParam('days', 30);
        $days = in_array($days, AiTraffic::PERIODS, true) ? $days : 30;

        $plugin = Plugin::getInstance();
        $traffic = $plugin->getAiTraffic();
        $verification = $plugin->getBotVerification();
        $checks = $plugin->hasFeature(Feature::VerifiedBotLog);

        $report = $traffic->report($site?->id, $days);
        $report['pages'] = self::landingPages($report['pages'], $site ?? $sites->getPrimarySite());

        return $this->renderTemplate('livehand-seo/ai-traffic/_index', [
            'report' => $report,
            'days' => $days,
            'periods' => AiTraffic::PERIODS,
            'site' => $site,
            'sites' => $sites->getAllSites(),
            'counting' => $traffic->isCounting(),
            'silence' => $traffic->silence($site !== null ? [(int)$site->id] : []),
            'silenceDays' => CrawlerSilence::DAYS,
            'checks' => $checks,
            'verifying' => $checks && $verification->isEnabled(),
            'proxyNotes' => $checks ? $verification->proxyNotes() : [],
            'retentionDays' => AiTraffic::RETENTION_DAYS,
            'purposes' => [
                BotPurpose::AiSearch->value => Craft::t('livehand-seo', 'AI search'),
                BotPurpose::AiUserFetch->value => Craft::t('livehand-seo', 'AI assistants fetching pages for a user'),
                BotPurpose::AiTraining->value => Craft::t('livehand-seo', 'AI training'),
                BotPurpose::Search->value => Craft::t('livehand-seo', 'Search engines, for comparison'),
            ],
            'canEditCrawlers' => Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_SETTINGS),
        ]);
    }

    /**
     * Landing pages with the page's title (when the person may view it) and
     * a link, looked up on the chosen site, or the primary site for "All sites".
     *
     * @param list<array{uri: string, hits: int, sources: list<string>}> $pages
     * @return list<array{uri: string, hits: int, sources: list<string>, title: string|null, url: string|null}>
     */
    private static function landingPages(array $pages, \craft\models\Site $site): array
    {
        $elements = Craft::$app->getElements();
        $user = Craft::$app->getUser()->getIdentity();
        $base = rtrim((string)$site->getBaseUrl(), '/');

        return array_map(static function(array $page) use ($elements, $user, $site, $base): array {
            $path = trim($page['uri'], '/');
            $element = $elements->getElementByUri($path === '' ? \craft\base\Element::HOMEPAGE_URI : $path, $site->id, true);
            $title = $element !== null && $user !== null && $element->canView($user) ? (string)($element->title ?? '') : '';

            return $page + [
                'title' => $title !== '' ? $title : null,
                'url' => $base !== '' ? $base . '/' . $path : null,
            ];
        }, $pages);
    }

    /** The daily counts for the chosen site and period, as CSV for spreadsheets and client reports. */
    public function actionExport(): Response
    {
        $siteHandle = Input::text($this->request->getQueryParam('forSite', ''));
        $site = $siteHandle !== '' ? Craft::$app->getSites()->getSiteByHandle($siteHandle) : null;
        $days = (int)$this->request->getQueryParam('days', 30);
        $days = in_array($days, [...AiTraffic::PERIODS, AiTraffic::RETENTION_DAYS], true) ? $days : 30;
        $csv = Plugin::getInstance()->getAiTraffic()->exportCsv($site?->id, $days);
        $name = 'ai-traffic-' . ($site?->handle ?? 'all-sites') . '-' . $days . 'd-' . date('Y-m-d') . '.csv';

        return $this->response->sendContentAsFile($csv, $name, ['mimeType' => 'text/csv']);
    }
}
