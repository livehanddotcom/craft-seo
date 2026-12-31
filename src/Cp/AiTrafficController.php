<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Feature;
use CraftCms\Cms\Site\Data\Site;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Engine\Crawl\BotPurpose;
use LiveHand\Seo\Engine\Crawl\CrawlerSilence;

final class AiTrafficController extends Screen
{
    public function index()
    {
        Gate::authorize(Plugin::PERMISSION_TRAFFIC);
        $sites = app(\CraftCms\Cms\Site\Sites::class);
        // Not "site": Craft adds that to every CP URL, which would make
        // "All sites" impossible to link to.
        $siteHandle = Input::text(request()->query('forSite', ''));
        $site = $siteHandle !== '' ? $sites->getSiteByHandle($siteHandle) : null;
        $days = (int)request()->query('days', '30');
        $days = in_array($days, AiTraffic::PERIODS, true) ? $days : 30;

        $traffic = app(AiTraffic::class);
        $verification = app(BotVerification::class);
        $checks = Feature::VerifiedBotLog->enabled();

        $report = $traffic->report($site?->id, $days);
        $report['pages'] = self::landingPages($report['pages'], $site ?? $sites->getPrimarySite());

        return $this->screen(Text::t('AI traffic'), SiteMenu::crumb($sites->getAllSites()->all(), $site, ['allSites' => true]))
            ->contentTemplate('livehand-seo/ai-traffic/_index', [
            'report' => $report,
            'days' => $days,
            'periods' => AiTraffic::PERIODS,
            'site' => $site,
            'sites' => $sites->getAllSites()->all(),
            'canChangeSettings' => \CraftCms\Cms\currentUser()?->isAdmin() && app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges,
            'counting' => $traffic->isCounting(),
            'silence' => $traffic->silence($site !== null ? [(int)$site->id] : []),
            'silenceDays' => CrawlerSilence::DAYS,
            'checks' => $checks,
            'doctorAvailable' => Feature::Doctor->enabled() && Gate::allows(Plugin::PERMISSION_ISSUES),
            'verifying' => $verification->isEnabled(),
            'proxyNotes' => $verification->proxyNotes(),
            'retentionDays' => AiTraffic::RETENTION_DAYS,
            'purposes' => [
                BotPurpose::AiSearch->value => Text::t('AI search'),
                BotPurpose::AiUserFetch->value => Text::t('AI assistants fetching pages for a user'),
                BotPurpose::AiTraining->value => Text::t('AI training'),
                BotPurpose::Search->value => Text::t('Search engines, for comparison'),
            ],
            'canEditCrawlers' => \Illuminate\Support\Facades\Route::has('livehand-seo.crawlers') && Gate::allows(Plugin::PERMISSION_SETTINGS),
        ]);
    }

    /**
     * Landing pages with the page's title (when the person may view it) and
     * a link, looked up on the chosen site, or the primary site for "All sites".
     *
     * @param list<array{uri: string, hits: int, sources: list<string>}> $pages
     * @return list<array{uri: string, hits: int, sources: list<string>, title: string|null, url: string|null}>
     */
    private static function landingPages(array $pages, Site $site): array
    {
        $elements = app(\CraftCms\Cms\Element\Elements::class);
        $user = \CraftCms\Cms\currentUserElement();
        $base = rtrim((string)$site->getBaseUrl(), '/');

        return array_map(static function(array $page) use ($elements, $user, $site, $base): array {
            $path = trim($page['uri'], '/');
            $element = $elements->getElementByUri($path === '' ? '__home__' : $path, $site->id, true);
            $title = $element !== null && $user !== null && $element->canView($user) ? (string)($element->title ?? '') : '';

            return $page + [
                'title' => $title !== '' ? $title : null,
                'url' => $base !== '' ? $base . '/' . $path : null,
            ];
        }, $pages);
    }

    /** The daily counts for the chosen site and period, as CSV for spreadsheets and client reports. */
    public function export()
    {
        Gate::authorize(Plugin::PERMISSION_TRAFFIC);
        $siteHandle = Input::text(request()->query('forSite', ''));
        $site = $siteHandle !== '' ? app(\CraftCms\Cms\Site\Sites::class)->getSiteByHandle($siteHandle) : null;
        $days = (int)request()->query('days', '30');
        $days = in_array($days, [...AiTraffic::PERIODS, AiTraffic::RETENTION_DAYS], true) ? $days : 30;
        $csv = app(AiTraffic::class)->exportCsv($site?->id, $days);
        $name = 'ai-traffic-' . ($site->handle ?? 'all-sites') . '-' . $days . 'd-' . date('Y-m-d') . '.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }
}
