<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Url;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Engine\NotFound\Suggestion;
use LiveHand\Seo\Engine\SiteFiles\SiteFile;
use LiveHand\Seo\Redirects\NotFoundLog;
use LiveHand\Seo\Feature;

final class NotFoundController extends Screen
{
    /** @internal also read by RedirectsController, to return here */
    public const SORTS = ['hits', 'recent', 'new'];

    /** @var array<string, string|int> the list's site, view, sort and page, for links back to it */
    private array $listParams = [];

    public function index(): CpScreenResponse
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        $sites = app(Sites::class);
        // Not "site": Craft adds that to every CP URL, which would make
        // "All sites" impossible to link to.
        $siteHandle = Input::text(request()->query('forSite', ''));
        $site = $siteHandle !== '' ? $sites->getSiteByHandle($siteHandle) : null;
        $ignored = request()->query('view') === 'ignored';
        $sort = Input::text(request()->query('sort', 'hits'));
        $sort = in_array($sort, self::SORTS, true) ? $sort : 'hits';

        $log = app(NotFoundLog::class);
        $filters = ['siteId' => $site?->id, 'ignored' => $ignored, 'sort' => $sort];
        $total = $log->list($filters + ['page' => 1])['total'];
        $pageCount = max(1, (int)ceil($total / $log::PAGE_SIZE));
        $page = min($pageCount, max(1, (int)request()->query('page', '1')));
        $rows = $log->list($filters + ['page' => $page])['rows'];
        // "Redirect…" comes back to this site, view, sort and page.
        $this->listParams = array_filter([
            'forSite' => $site?->handle,
            'view' => $ignored ? 'ignored' : null,
            'sort' => $sort !== 'hits' ? $sort : null,
            'page' => $page > 1 ? $page : null,
        ], static fn($value): bool => $value !== null);

        return $this->screen('404s', Text::t('404s'), SiteMenu::crumb($sites->getAllSites()->all(), $site, ['allSites' => true]))
            ->contentTemplate('livehand-seo/not-found/_index', [
            'rows' => array_map(fn(array $row): array => $this->present($row, !$ignored), $rows),
            'total' => $total,
            'page' => $page,
            'pageCount' => $pageCount,
            'site' => $site,
            'sites' => $sites->getAllSites()->all(),
            'canChangeSettings' => \CraftCms\Cms\currentUser()?->isAdmin() && app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges,
            'ignored' => $ignored,
            'sort' => $sort,
            'openCount' => $log->count(false, $site?->id),
            'ignoredCount' => $log->count(true, $site?->id),
            'logging' => $log->isLogging(),
            'retentionDays' => Plugin::settings()->notFoundRetentionDays,
            'daily' => $log->daily($site?->id),
            'days' => $log::CHART_DAYS,
        ]);
    }

    /** The listed addresses (one site or all, to fix or ignored) as a CSV file. */
    public function export()
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        $siteHandle = Input::text(request()->query('forSite', ''));
        $site = $siteHandle !== '' ? app(Sites::class)->getSiteByHandle($siteHandle) : null;
        $ignored = request()->query('view') === 'ignored';
        $csv = app(NotFoundLog::class)->exportCsv($site?->id, $ignored);

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="404s-'.($site ? $site->handle.'-' : '').date('Y-m-d').'.csv"',
        ]);
    }

    public function ignore()
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        $ignored = (bool)request()->input('ignored', true);
        $count = app(NotFoundLog::class)->setIgnored($this->ids(), $ignored);

        return $this->asSuccess($ignored
            ? Text::t('{count, plural, =1{1 address} other{# addresses}} ignored. They’re no longer listed, but still counted.', ['count' => $count])
            : Text::t('{count, plural, =1{1 address} other{# addresses}} restored.', ['count' => $count]));
    }

    /** Answers the 404s with 410 Gone (a redirect), which takes them off the list. */
    public function gone()
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        $count = app(NotFoundLog::class)->markGone($this->ids());

        return $this->asSuccess(Text::t('{count, plural, =1{1 address} other{# addresses}} now answer with 410 Gone.', ['count' => $count]));
    }

    public function delete()
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        $count = app(NotFoundLog::class)->delete($this->ids());

        return $this->asSuccess(Text::t('{count, plural, =1{1 address} other{# addresses}} removed from the log.', ['count' => $count]));
    }

    /** Removes every listed (not ignored) 404, for one site or all. */
    public function clear()
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        $siteId = request()->input('siteId');
        $siteId = is_numeric($siteId) && app(Sites::class)->getSiteById((int)$siteId) !== null ? (int)$siteId : null;
        $count = app(NotFoundLog::class)->clear($siteId);

        return $this->asSuccess(Text::t('{count, plural, =1{1 address} other{# addresses}} removed from the log.', ['count' => $count]));
    }

    // Helpers ----------------------------------------------------------------

    /** @return list<int> */
    private function ids(): array
    {
        $ids = request()->input('ids', []);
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
        $suggestions = $withSuggestions ? app(NotFoundLog::class)->suggestions($uri, $siteId) : [];
        $best = $suggestions[0] ?? null;
        // A site file (ads.txt, security.txt…) asked for before it was added.
        $siteFile = null;
        foreach (SiteFile::cases() as $file) {
            if (strtolower(trim($uri, '/')) === ltrim($file->path(), '/')) {
                $siteFile = $file;
            }
        }
        $site = app(Sites::class)->getSiteById($siteId);
        // A site file is only served at a host's root, and only admins with
        // the settings permission can add one.
        if (!$site || trim((string)parse_url((string)$site->getBaseUrl(), PHP_URL_PATH), '/') !== '') {
            $siteFile = null;
        }
        $canAddSiteFile = $siteFile && Feature::SiteFiles->enabled() && Gate::allows(Plugin::PERMISSION_SETTINGS);

        return [
            'id' => (int)$row['id'],
            'uri' => '/' . $uri,
            'site' => $site,
            'siteFile' => $siteFile !== null,
            'siteFileUrl' => $canAddSiteFile
                ? Url::cpUrl('livehand/seo/site-files/' . $site->handle) : null,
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
            'redirectUrl' => Url::cpUrl('livehand/seo/redirects/new', array_filter([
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
            Suggestion::SAME_ADDRESS => Text::t('Same address, written differently'),
            Suggestion::SAME_SLUG => Text::t('Same name, in another place'),
            Suggestion::PARENT => Text::t('The page above it'),
            default => Text::t('Similar name'),
        };
    }
}
