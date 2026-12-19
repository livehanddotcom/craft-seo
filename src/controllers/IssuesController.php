<?php

namespace livehand\seo\controllers;

use Craft;
use livehand\seo\helpers\Input;
use craft\base\ElementInterface;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\web\Controller;
use livehand\seo\engine\Checks\Catalog;
use livehand\seo\Feature;
use livehand\seo\helpers\FindingText;
use livehand\seo\Plugin;
use livehand\seo\services\BulkEditor;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * LiveHand → SEO issues: what the SEO checks found across the site, by
 * issue, most serious first, and the pages with each one.
 */
class IssuesController extends Controller
{
    public const PAGE_SIZE = 50;

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Plugin::PERMISSION_ISSUES);
        if (!Plugin::getInstance()->hasFeature(Feature::LocalChecks)) {
            throw new ForbiddenHttpException('SEO checks aren’t included in this edition.');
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
        // Only the sites the person may edit; "All sites" only if that's all of them.
        $editable = $sites->getEditableSites();
        $allEditable = count($editable) === count($sites->getAllSites());
        if ($site !== null && !in_array($site->id, array_column($editable, 'id'), true)) {
            throw new ForbiddenHttpException('You can’t edit that site.');
        }
        if ($site === null && !$allEditable) {
            $site = $editable[0] ?? throw new ForbiddenHttpException('You can’t edit any site.');
        }
        $checkId = Input::text($this->request->getQueryParam('check', ''));
        $findings = Plugin::getInstance()->getFindings();
        $variables = [
            'site' => $site,
            'sites' => $editable,
            'allSites' => $allEditable,
            'checkedCount' => $findings->checkedCount($site?->id),
        ];

        if (!isset(Catalog::all()[$checkId])) {
            $rows = [];
            foreach ($findings->counts($site?->id) as $id => $count) {
                $rows[] = FindingText::presentCheck($id) + ['count' => $count];
            }

            return $this->renderTemplate('livehand-seo/issues/_index', $variables + ['rows' => $rows]);
        }

        $total = $findings->pages($checkId, $site?->id, 0, 0)['total'];
        $pageCount = max(1, (int)ceil($total / self::PAGE_SIZE));
        $page = min($pageCount, max(1, (int)$this->request->getQueryParam('page', 1)));
        $result = $findings->pages($checkId, $site?->id, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        $elements = $this->elements($result['rows']);

        $pages = array_map(static function(array $row) use ($checkId, $elements, $sites): array {
            $element = $elements[$row['elementId'] . ':' . $row['siteId']] ?? null;

            return [
                'element' => $element,
                'title' => $element !== null ? (string)$element : Craft::t('livehand-seo', 'Element {id}', ['id' => $row['elementId']]),
                'editUrl' => $element?->getCpEditUrl(),
                'uri' => $element?->uri,
                'site' => $sites->getSiteById($row['siteId']),
                // A page the person can't view: its values (a duplicate title, say) aren't shown either.
                'detail' => $element !== null ? FindingText::detail($checkId, $row['data']) : null,
            ];
        }, $result['rows']);

        return $this->renderTemplate('livehand-seo/issues/_check', $variables + [
            'check' => FindingText::presentCheck($checkId),
            'bulkUrl' => $this->bulkUrl($checkId, $site),
            'pages' => $pages,
            'total' => $total,
            'page' => $page,
            'pageCount' => $pageCount,
        ]);
    }

    /**
     * The bulk SEO editor, filtered to this issue, for issues a title or
     * description fixes, when the person can use it. Null otherwise.
     */
    private function bulkUrl(string $checkId, ?Site $site): ?string
    {
        $plugin = Plugin::getInstance();
        if (!in_array($checkId, BulkEditor::ISSUES, true) || !$plugin->getBulkEditor()->isAvailable() || !Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_BULK)) {
            return null;
        }
        $site ??= Craft::$app->getSites()->getEditableSites()[0] ?? null;

        return $site !== null ? UrlHelper::cpUrl('livehand/seo/bulk', ['site' => $site->handle, 'issue' => $checkId]) : null;
    }

    /**
     * The listed elements, any type, keyed "elementId:siteId", in a query
     * per type and site rather than one per row.
     *
     * @param list<array{elementId: int, siteId: int, data: array<string, mixed>}> $rows
     * @return array<string, ElementInterface>
     */
    private function elements(array $rows): array
    {
        $idsBySite = [];
        foreach ($rows as $row) {
            $idsBySite[$row['siteId']][] = $row['elementId'];
        }
        $service = Craft::$app->getElements();
        $user = Craft::$app->getUser()->getIdentity();
        $out = [];
        foreach ($idsBySite as $siteId => $ids) {
            foreach ($service->getElementTypesByIds($ids) as $type) {
                /** @var class-string<ElementInterface> $type */
                foreach ($type::find()->id($ids)->siteId($siteId)->status(null)->all() as $element) {
                    // Pages the person can't view are listed without their title, address or edit link.
                    if ($user !== null && $service->canView($element, $user)) {
                        $out[$element->id . ':' . $siteId] = $element;
                    }
                }
            }
        }

        return $out;
    }
}
