<?php

namespace livehand\seo\controllers;

use Craft;
use livehand\seo\helpers\Dates;
use livehand\seo\helpers\Input;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use livehand\seo\engine\NotFound\Suggestion;
use livehand\seo\Feature;
use livehand\seo\engine\SiteFiles\SiteFile;
use livehand\seo\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * LiveHand → 404s: addresses that ended in "Page not found", most
 * requested first, with suggested pages and a prefilled redirect for each.
 */
class NotFoundController extends Controller
{
    /** @internal also read by RedirectsController, to return here */
    public const SORTS = ['hits', 'recent', 'new'];

    /** @var array<string, string|int> the list's site, view, sort and page, for links back to it */
    private array $listParams = [];

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Plugin::PERMISSION_REDIRECTS);
        $plugin = Plugin::getInstance();
        if (!$plugin->hasFeature(Feature::NotFoundLog) || !$plugin->hasFeature(Feature::Redirects)) {
            throw new ForbiddenHttpException('The 404 log isn’t included in this edition.');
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
        $ignored = $this->request->getQueryParam('view') === 'ignored';
        $sort = Input::text($this->request->getQueryParam('sort', 'hits'));
        $sort = in_array($sort, self::SORTS, true) ? $sort : 'hits';

        $log = Plugin::getInstance()->getNotFoundLog();
        $filters = ['siteId' => $site?->id, 'ignored' => $ignored, 'sort' => $sort];
        $total = $log->list($filters + ['page' => 1])['total'];
        $pageCount = max(1, (int)ceil($total / $log::PAGE_SIZE));
        $page = min($pageCount, max(1, (int)$this->request->getQueryParam('page', 1)));
        $rows = $log->list($filters + ['page' => $page])['rows'];
        // "Redirect…" comes back to this site, view, sort and page.
        $this->listParams = array_filter([
            'forSite' => $site?->handle,
            'view' => $ignored ? 'ignored' : null,
            'sort' => $sort !== 'hits' ? $sort : null,
            'page' => $page > 1 ? $page : null,
        ], static fn($value): bool => $value !== null);

        return $this->renderTemplate('livehand-seo/not-found/_index', [
            'rows' => array_map(fn(array $row): array => $this->present($row, !$ignored), $rows),
            'total' => $total,
            'page' => $page,
            'pageCount' => $pageCount,
            'site' => $site,
            'sites' => $sites->getAllSites(),
            'ignored' => $ignored,
            'sort' => $sort,
            'openCount' => $log->count(false, $site?->id),
            'ignoredCount' => $log->count(true, $site?->id),
            'logging' => $log->isLogging(),
            'retentionDays' => Plugin::getInstance()->getSettings()->notFoundRetentionDays,
            'daily' => $log->daily($site?->id),
            'days' => $log::CHART_DAYS,
        ]);
    }

    /** The listed addresses (one site or all, to fix or ignored) as a CSV file. */
    public function actionExport(): Response
    {
        $siteHandle = Input::text($this->request->getQueryParam('forSite', ''));
        $site = $siteHandle !== '' ? Craft::$app->getSites()->getSiteByHandle($siteHandle) : null;
        $ignored = $this->request->getQueryParam('view') === 'ignored';
        $csv = Plugin::getInstance()->getNotFoundLog()->exportCsv($site?->id, $ignored);

        return $this->response->sendContentAsFile($csv, '404s-' . ($site !== null ? $site->handle . '-' : '') . date('Y-m-d') . '.csv', ['mimeType' => 'text/csv']);
    }

    public function actionIgnore(): ?Response
    {
        $this->requirePostRequest();
        $ignored = (bool)$this->request->getBodyParam('ignored', true);
        $count = Plugin::getInstance()->getNotFoundLog()->setIgnored($this->ids(), $ignored);

        return $this->asSuccess($ignored
            ? Craft::t('livehand-seo', '{count, plural, =1{1 address} other{# addresses}} ignored. They’re no longer listed, but still counted.', ['count' => $count])
            : Craft::t('livehand-seo', '{count, plural, =1{1 address} other{# addresses}} restored.', ['count' => $count]));
    }

    /** Answers the 404s with 410 Gone (a redirect), which takes them off the list. */
    public function actionGone(): ?Response
    {
        $this->requirePostRequest();
        $count = Plugin::getInstance()->getNotFoundLog()->markGone($this->ids());

        return $this->asSuccess(Craft::t('livehand-seo', '{count, plural, =1{1 address} other{# addresses}} now answer with 410 Gone.', ['count' => $count]));
    }

    public function actionDelete(): ?Response
    {
        $this->requirePostRequest();
        $count = Plugin::getInstance()->getNotFoundLog()->delete($this->ids());

        return $this->asSuccess(Craft::t('livehand-seo', '{count, plural, =1{1 address} other{# addresses}} removed from the log.', ['count' => $count]));
    }

    /** Removes every listed (not ignored) 404, for one site or all. */
    public function actionClear(): ?Response
    {
        $this->requirePostRequest();
        $siteId = $this->request->getBodyParam('siteId');
        $siteId = is_numeric($siteId) && Craft::$app->getSites()->getSiteById((int)$siteId) !== null ? (int)$siteId : null;
        $count = Plugin::getInstance()->getNotFoundLog()->clear($siteId);

        return $this->asSuccess(Craft::t('livehand-seo', '{count, plural, =1{1 address} other{# addresses}} removed from the log.', ['count' => $count]));
    }

    // Helpers ----------------------------------------------------------------

    /** @return list<int> */
    private function ids(): array
    {
        $ids = $this->request->getBodyParam('ids', []);
        $ids = is_array($ids) ? $ids : [$ids];

        return array_values(array_unique(array_map('intval', array_filter($ids, 'is_numeric'))));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row, bool $withSuggestions): array
    {
        $siteId = (int)$row['siteId'];
        $uri = (string)$row['uri'];
        $suggestions = $withSuggestions ? Plugin::getInstance()->getNotFoundLog()->suggestions($uri, $siteId) : [];
        $best = $suggestions[0] ?? null;
        // A site file (ads.txt, security.txt…) asked for before it was added.
        $siteFile = null;
        foreach (SiteFile::cases() as $file) {
            if (strtolower(trim($uri, '/')) === ltrim($file->path(), '/')) {
                $siteFile = $file;
            }
        }
        $site = Craft::$app->getSites()->getSiteById($siteId);
        // A site file is only served at a host's root, and only admins with
        // the settings permission can add one.
        $siteFiles = Plugin::getInstance()->getSiteFiles();
        if ($siteFile !== null && ($site === null || !$siteFiles->isAtHostRoot($site))) {
            $siteFile = null;
        }
        $canAddSiteFile = $siteFile !== null && $siteFiles->available()
            && Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_SETTINGS);

        return [
            'id' => (int)$row['id'],
            'uri' => '/' . $uri,
            'site' => $site,
            'siteFile' => $siteFile !== null,
            'siteFileUrl' => $canAddSiteFile && $site !== null
                ? UrlHelper::cpUrl('livehand/seo/site-files/' . $site->handle) : null,
            'hitCount' => (int)$row['hitCount'],
            'botHits' => (int)$row['botHits'],
            'lastBot' => $row['lastBot'],
            'lastReferrer' => $row['lastReferrer'],
            'deletedTitle' => $row['deletedTitle'] ?? null,
            'firstSeenAt' => Dates::local($row['firstSeenAt']),
            'lastSeenAt' => Dates::local($row['lastSeenAt']),
            'suggestions' => array_map(static fn(Suggestion $s): array => [
                'uri' => '/' . $s->candidate->uri,
                'title' => $s->candidate->title,
                'reason' => self::reasonLabel($s->reason),
            ], $suggestions),
            'redirectUrl' => UrlHelper::cpUrl('livehand/seo/redirects/new', array_filter([
                'source' => $uri,
                'siteId' => $siteId,
                'destination' => $best?->candidate->uri,
                'from' => '404s',
                'back' => $this->listParams ?: null,
            ], static fn($value): bool => $value !== null)),
        ];
    }

    private static function reasonLabel(string $reason): string
    {
        return match ($reason) {
            Suggestion::SAME_ADDRESS => Craft::t('livehand-seo', 'Same address, written differently'),
            Suggestion::SAME_SLUG => Craft::t('livehand-seo', 'Same name, in another place'),
            Suggestion::PARENT => Craft::t('livehand-seo', 'The page above it'),
            default => Craft::t('livehand-seo', 'Similar name'),
        };
    }
}
