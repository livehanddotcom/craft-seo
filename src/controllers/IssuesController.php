<?php

namespace livehand\seo\controllers;

use Craft;
use livehand\seo\helpers\Input;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\UrlHelper;
use craft\models\EntryType;
use craft\models\Site;
use craft\web\Controller;
use livehand\seo\db\Table;
use livehand\seo\engine\Checks\Catalog;
use livehand\seo\Feature;
use livehand\seo\helpers\ContentUse;
use livehand\seo\helpers\FindingText;
use livehand\seo\Plugin;
use livehand\seo\services\BulkEditor;
use livehand\seo\services\CategoryConversion;
use livehand\seo\services\TemplatePages;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * LiveHand → SEO issues: what the SEO checks found across the site, by
 * issue, most serious first, and the pages with each one.
 */
class IssuesController extends Controller
{
    public const PAGE_SIZE = 50;

    /** Issues a field of the entry type can fix on all of its pages, and the default that names the field. */
    private const FIELD_CHECKS = ['description.missing' => 'description', 'social-image.missing' => 'ogImageField'];

    /** How many entry types an issue's page suggests a field for: counting their content takes time. */
    private const MAX_SUGGESTIONS = 10;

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

    public function actionAssignDefaults(): Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(true);
        $this->requirePermission(Plugin::PERMISSION_DEFAULTS);
        $uid = Input::text($this->request->getRequiredBodyParam('groupUid'));
        $target = Input::text($this->request->getRequiredBodyParam('entryTypeUid'));
        $type = Craft::$app->getEntries()->getEntryTypeByUid($target);
        if (!isset(CategoryConversion::issues()[$uid]) || !$type || !CategoryConversion::writable()) {
            throw new ForbiddenHttpException('Choose a listed category group and entry type where admin changes are allowed.');
        }
        if (CategoryConversion::assign($uid, $type)) {
            Craft::$app->getSession()->setNotice(Craft::t('livehand-seo', 'SEO defaults assigned.'));
        } else {
            Craft::$app->getSession()->setError(Craft::t('livehand-seo', 'This entry type has different defaults. Review them before assigning these settings.'));
        }

        return $this->redirect(UrlHelper::cpUrl('livehand/seo/issues'));
    }

    /**
     * Takes the description or the picture of every page of an entry type
     * from one of its fields: one setting instead of an edit on each page.
     */
    public function actionUseField(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_DEFAULTS);
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            throw new ForbiddenHttpException('SEO defaults can only be changed where admin changes are allowed.');
        }
        $entryType = Craft::$app->getEntries()->getEntryTypeByUid(Input::text($this->request->getRequiredBodyParam('entryType')))
            ?? throw new BadRequestHttpException('Unknown entry type');
        $checkId = Input::text($this->request->getRequiredBodyParam('check'));
        $suggestion = self::suggestion($checkId, $entryType);
        // As it was offered: the content may have changed since.
        if ($suggestion === null || $suggestion['value'] !== Input::text($this->request->getRequiredBodyParam('value'))) {
            Craft::$app->getSession()->setError(Craft::t('livehand-seo', 'That field no longer fits. Nothing was changed.'));

            return $this->redirectToPostedUrl();
        }
        $defaults = Plugin::getInstance()->getDefaults();
        $defaults->saveEntryTypeDefaults((string)$entryType->uid, [$suggestion['key'] => $suggestion['value']] + $defaults->getEntryTypeDefaults((string)$entryType->uid));
        Craft::$app->getSession()->setNotice(Craft::t('livehand-seo', 'Defaults saved. Pages are being updated in the background.'));

        return $this->redirectToPostedUrl();
    }

    /**
     * The field that would fill this gap on an entry type's pages, unless
     * its defaults name one already.
     *
     * @return array{key: string, value: string, field: string, text: string}|null
     */
    private static function suggestion(string $checkId, EntryType $entryType): ?array
    {
        $key = self::FIELD_CHECKS[$checkId] ?? null;
        $stored = $key !== null ? Plugin::getInstance()->getDefaults()->getEntryTypeDefaults((string)$entryType->uid) : [];

        return $key !== null && ($stored[$key] ?? '') === '' ? ContentUse::suggestions($entryType)[$key] ?? null : null;
    }

    /**
     * For a missing description or picture: the entry types whose pages lack
     * it though one of their fields has it, the ones with the most pages first.
     *
     * @return list<array{entryType: EntryType, pages: int, suggestion: array{key: string, value: string, field: string, text: string}}>
     */
    private function suggestions(string $checkId, ?Site $site): array
    {
        if (!isset(self::FIELD_CHECKS[$checkId])) {
            return [];
        }
        $counts = (new Query())
            ->select(['entries.typeId', 'pages' => 'COUNT(*)'])
            ->from(['findings' => Table::FINDINGS])
            ->innerJoin(['entries' => CraftTable::ENTRIES], '[[entries.id]] = [[findings.elementId]]')
            ->where(['findings.checkId' => $checkId])
            ->andFilterWhere(['findings.siteId' => $site?->id])
            ->groupBy(['entries.typeId'])
            ->orderBy(['pages' => SORT_DESC])
            ->limit(self::MAX_SUGGESTIONS)
            ->pairs();
        $found = [];
        foreach ($counts as $typeId => $pages) {
            $entryType = Craft::$app->getEntries()->getEntryTypeById((int)$typeId);
            $suggestion = $entryType !== null ? self::suggestion($checkId, $entryType) : null;
            if ($suggestion !== null) {
                $found[] = ['entryType' => $entryType, 'pages' => (int)$pages, 'suggestion' => $suggestion];
            }
        }

        return $found;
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

            $groups = Craft::$app->getUser()->getIsAdmin() ? CategoryConversion::issues() : [];
            return $this->renderTemplate('livehand-seo/issues/_index', $variables + [
                'rows' => $rows,
                'gaps' => Plugin::getInstance()->getIdentity()->gaps($site?->id),
                'categoryDefaults' => $groups,
                'targets' => $groups && CategoryConversion::writable() ? Craft::$app->getEntries()->getAllEntryTypes() : [],
            ]);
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
            'suggestions' => $this->suggestions($checkId, $site),
            'canUseField' => Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_DEFAULTS),
            'canEditDefaults' => Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
            'bulkUrl' => $this->bulkUrl($checkId, $site),
            // Few enough for one list, so it's on the first page.
            'withoutEntry' => $page === 1 ? self::withoutEntry($checkId, $site) : [],
            'pages' => $pages,
            'total' => $total,
            'page' => $page,
            'pageCount' => $pageCount,
        ]);
    }

    /**
     * The pages without an entry that have this issue, as the list shows them.
     *
     * @return list<array{title: string, editUrl: string|null, uri: string, site: Site|null, detail: string|null}>
     */
    private static function withoutEntry(string $checkId, ?Site $site): array
    {
        $canEdit = Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_PAGES);

        return array_map(static fn(array $row): array => [
            'title' => $row['page']->label() ?? Craft::t('livehand-seo', 'Homepage'),
            'editUrl' => $canEdit ? TemplatePages::editUrl($row['page']) : null,
            'uri' => $row['page']->uri,
            'site' => Craft::$app->getSites()->getSiteById($row['page']->siteId),
            'detail' => FindingText::detail($checkId, $row['data']),
        ], Plugin::getInstance()->getFindings()->templatePagesWith($checkId, $site?->id));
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
