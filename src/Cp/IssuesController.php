<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Feature;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Url;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Engine\Checks\Catalog;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\Defaults;
use LiveHand\Seo\Publishing\PageList;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class IssuesController extends Screen
{
    public const PAGE_SIZE = 50;

    /** Issues a field of the entry type can fix on all of its pages, and the default that names the field. */
    private const FIELD_CHECKS = ['description.missing' => 'description', 'social-image.missing' => 'ogImageField'];

    /** How many entry types an issue's page suggests a field for: counting their content takes time. */
    private const MAX_SUGGESTIONS = 10;

    /**
     * Takes the description or the picture of every page of an entry type
     * from one of its fields: one setting instead of an edit on each page.
     */
    public function useField()
    {
        Gate::authorize(Plugin::PERMISSION_ISSUES);
        Gate::authorize(Plugin::PERMISSION_DEFAULTS);
        if (!self::canEditDefaults()) {
            throw new AccessDeniedHttpException('SEO defaults can only be changed where admin changes are allowed.');
        }
        $entryType = app(EntryTypes::class)->getEntryTypeByUid(Input::text($this->required('entryType')))
            ?? throw new BadRequestHttpException('Unknown entry type');
        $checkId = Input::text($this->required('check'));
        $suggestion = self::suggestion($checkId, $entryType);
        // As it was offered: the content may have changed since.
        if ($suggestion === null || $suggestion['value'] !== Input::text($this->required('value'))) {
            $this->setFailFlash(Text::t('That field no longer fits. Nothing was changed.'));
        } else {
            $defaults = app(Defaults::class);
            $defaults->saveEntryTypeDefaults($entryType->uid, [$suggestion['key'] => $suggestion['value']] + $defaults->getEntryTypeDefaults($entryType->uid));
            $this->setSuccessFlash(Text::t('Defaults saved. Pages are being updated in the background.'));
        }

        return redirect(Url::cpUrl('livehand/seo/issues', array_filter(['check' => $checkId, 'forSite' => Input::text(request()->input('forSite'))])));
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
        $stored = $key !== null ? app(Defaults::class)->getEntryTypeDefaults($entryType->uid) : [];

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
        $counts = DB::table('livehandseo_findings', 'findings')
            ->join(Table::ENTRIES.' as entries', 'entries.id', '=', 'findings.elementId')
            ->where('findings.checkId', $checkId)
            ->when($site, fn ($query) => $query->where('findings.siteId', $site->id))
            ->select('entries.typeId')->selectRaw('count(*) as pages')
            ->groupBy('entries.typeId')->orderByDesc('pages')->limit(self::MAX_SUGGESTIONS)
            ->pluck('pages', 'typeId');
        $found = [];
        foreach ($counts as $typeId => $pages) {
            $entryType = app(EntryTypes::class)->getEntryTypeById((int)$typeId);
            $suggestion = $entryType !== null ? self::suggestion($checkId, $entryType) : null;
            if ($suggestion !== null) {
                $found[] = ['entryType' => $entryType, 'pages' => (int)$pages, 'suggestion' => $suggestion];
            }
        }

        return $found;
    }

    private static function canEditDefaults(): bool
    {
        return app(GeneralConfig::class)->allowAdminChanges;
    }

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

        $screen = (new ScreenResponse())
            ->crumbs(array_filter([SiteMenu::crumb($editable, $site, ['allSites' => $allEditable])]))
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL);
        if (!isset(Catalog::all()[$checkId])) {
            $rows = [];
            foreach ($findings->counts($site?->id) as $id => $count) {
                $rows[] = FindingText::presentCheck($id) + ['count' => $count];
            }

            return $screen->title(Text::t('SEO issues'))->contentTemplate('livehand-seo/issues/_index', $variables + [
                'rows' => $rows,
                'gaps' => app(Identity::class)->gaps($site?->id),
            ]);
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
            'suggestions' => $this->suggestions($checkId, $site),
            'canUseField' => Gate::allows(Plugin::PERMISSION_DEFAULTS),
            'canEditDefaults' => self::canEditDefaults(),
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
        $canEdit = Gate::allows(Plugin::PERMISSION_PAGES);

        return array_map(static fn(array $row): array => [
            'title' => $row['page']->label() ?? Text::t('Homepage'),
            'editUrl' => $canEdit ? PageList::editUrl($row['page']) : null,
            'uri' => $row['page']->uri,
            'site' => app(\CraftCms\Cms\Site\Sites::class)->getSiteById($row['page']->siteId),
            'detail' => FindingText::detail($checkId, $row['data']),
        ], app(Findings::class)->templatePagesWith($checkId, $site?->id));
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
