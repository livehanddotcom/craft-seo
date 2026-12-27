<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Feature;
use CraftCms\Cms\Cp\Data\NavItem;
use CraftCms\Cms\Cp\Events\CpNavItemsResolving;
use CraftCms\Cms\Support\Url;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use LiveHand\Seo\Plugin;

final class Navigation
{
    private const PAGES = [
        'overview' => ['Overview', null],
        'issues' => ['SEO issues', Plugin::PERMISSION_ISSUES],
        'bulk' => ['Bulk SEO editor', Plugin::PERMISSION_BULK],
        'redirects' => ['Redirects', Plugin::PERMISSION_REDIRECTS],
        '404s' => ['404s', Plugin::PERMISSION_REDIRECTS],
        'ai-traffic' => ['AI traffic', Plugin::PERMISSION_TRAFFIC],
        'doctor' => ['Doctor', Plugin::PERMISSION_ISSUES],
        'defaults' => ['SEO defaults', Plugin::PERMISSION_DEFAULTS],
        'identity' => ['Identity', Plugin::PERMISSION_DEFAULTS],
        'sitemaps' => ['Sitemaps', Plugin::PERMISSION_DEFAULTS],
        'crawlers' => ['Crawlers & AI', Plugin::PERMISSION_SETTINGS],
        'llms-txt' => ['llms.txt', Plugin::PERMISSION_SETTINGS],
        'site-files' => ['Site files', Plugin::PERMISSION_SETTINGS],
    ];

    public static function items(): array
    {
        $items = [];
        if (app(Setup::class)->shouldOffer()) {
            $items[] = (new NavItem())->label(Text::t('Set up'))->href('livehand/seo/setup')->id('seo-setup');
        }
        $features = [
            'doctor' => Feature::Doctor->enabled(),
            'issues' => Feature::LocalChecks->enabled(),
            'bulk' => Feature::BulkEditor->enabled(),
            'redirects' => Feature::Redirects->enabled(),
            '404s' => Feature::Redirects->enabled() && Feature::NotFoundLog->enabled(),
            'ai-traffic' => Feature::BotAnalytics->enabled(),
            'llms-txt' => Feature::LlmsTxt->enabled(),
            'site-files' => Feature::SiteFiles->enabled(),
        ];
        foreach (self::PAGES as $key => [$label, $permission]) {
            if (($features[$key] ?? true) && Route::has("livehand-seo.$key") && ($permission ? Gate::allows($permission) : Plugin::canViewOverview())) {
                $item = (new NavItem())->label(Text::t($label))->href("livehand/seo/$key")->id("seo-$key");
                if ($key === 'doctor') {
                    $item->badgeCount(app(\LiveHand\Seo\Background\Doctor::class)->brokenCount());
                }
                $items[] = $item;
            }
        }

        return $items;
    }

    public function handle(CpNavItemsResolving $event): void
    {
        $items = self::items();
        if (!$items) {
            return;
        }
        $plugin = Plugin::getInstance();
        foreach ($event->navItems as $item) {
            if (in_array($item->href, [Plugin::NAV_URL, Url::cpUrl(Plugin::NAV_URL)], true)) {
                if ($plugin->isRenamed()) {
                    $item->label($plugin->cpName());
                }
                $item->subnav(array_merge($item->subnav ?: [], $items));
                return;
            }
        }
        $event->navItems[] = (new NavItem())->label($plugin->productName())
            ->href(Plugin::NAV_URL)->icon(dirname(__DIR__).'/icon-mask.svg')->subnav($items);
    }
}
