<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Feature;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Url;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Engine\Checks\Catalog;
use LiveHand\Seo\Plugin;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class IssuesController extends Screen
{
    public const PAGE_SIZE = 50;

    public function index(): CpScreenResponse
    {
        Gate::authorize(Plugin::PERMISSION_ISSUES);
        $sites = app(\CraftCms\Cms\Site\Sites::class);
        // Not "site": Craft adds that to every CP URL, which would make
        // "All sites" impossible to link to.
        $siteHandle = Input::text(request()->query('forSite', ''));
        $site = $siteHandle !== '' ? $sites->getSiteByHandle($siteHandle) : null;
        // Only the sites the person may edit; "All sites" only if that's all of them.
        $editable = $sites->getEditableSites()->all();
        $allEditable = count($editable) === count($sites->getAllSites());
        if ($site !== null && !in_array($site->id, array_column($editable, 'id'), true)) {
            throw new AccessDeniedHttpException('You can’t edit that site.');
        }
        if ($site === null && !$allEditable) {
            $site = $editable[0] ?? throw new AccessDeniedHttpException('You can’t edit any site.');
        }
        $checkId = Input::text(request()->query('check', ''));
        $findings = app(Findings::class);
        $variables = [
            'site' => $site,
            'sites' => $editable,
            'allSites' => $allEditable,
            'checkedCount' => $findings->checkedCount($site?->id),
        ];

        $screen = (new ScreenResponse())->selectedSubnavItem('seo-issues')
            ->crumbs(array_filter([SiteMenu::crumb($editable, $site, ['allSites' => $allEditable])]))
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL);
        if (!isset(Catalog::all()[$checkId])) {
            $rows = [];
            foreach ($findings->counts($site?->id) as $id => $count) {
                $rows[] = FindingText::presentCheck($id) + ['count' => $count];
            }

            return $screen->title(Text::t('SEO issues'))->contentTemplate('livehand-seo/issues/_index', $variables + ['rows' => $rows]);
        }

        $total = $findings->pages($checkId, $site?->id, 0, 0)['total'];
        $pageCount = max(1, (int)ceil($total / self::PAGE_SIZE));
        $page = min($pageCount, max(1, (int)request()->query('page', '1')));
        $result = $findings->pages($checkId, $site?->id, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        $elements = $this->elements($result['rows']);

        $pages = array_map(static function(array $row) use ($checkId, $elements, $sites): array {
            // Not for a page this person may not view.
            $element = ($elements[$row['elementId'] . ':' . $row['siteId']] ?? null) ?: null;

            return [
                'element' => $element,
                'title' => $element !== null ? (string)$element : Text::t('Element {id}', ['id' => $row['elementId']]),
                'editUrl' => $element?->getCpEditUrl(),
                'uri' => $element?->uri,
                'site' => $sites->getSiteById($row['siteId']),
                // A page the person can't view: its values (a duplicate title, say) aren't shown either.
                'detail' => $element !== null ? FindingText::detail($checkId, $row['data']) : null,
            ];
        }, $result['rows']);

        return $screen->title(FindingText::presentCheck($checkId)['label'])
            ->addCrumb(Text::t('SEO issues'), 'livehand/seo/issues'.($site ? '?forSite='.$site->handle : ''))
            ->contentTemplate('livehand-seo/issues/_check', $variables + [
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
        if (!Feature::BulkEditor->enabled() || !in_array($checkId, BulkEditor::ISSUES, true) || !Gate::allows(Plugin::PERMISSION_BULK)) {
            return null;
        }
        $site ??= app(\CraftCms\Cms\Site\Sites::class)->getEditableSites()->first();

        return $site ? Url::cpUrl('livehand/seo/bulk', ['site' => $site->handle, 'issue' => $checkId]) : null;
    }
}
