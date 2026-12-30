<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Dashboard\Dashboard;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Url;
use LiveHand\Seo\OverviewWidget;
use LiveHand\Seo\Plugin;

final class OverviewController
{
    public function landing()
    {
        $items = Navigation::items();
        abort_unless($items !== [], 403);

        return redirect(Url::cpUrl($items[0]->href));
    }

    public function index(Dashboard $dashboard): CpScreenResponse
    {
        abort_unless(Plugin::canViewOverview(), 403);
        $access = SearchAccess::note();
        $cards = (new Overview())->cards($access);

        return (new ScreenResponse())->title(Text::t('Overview'))
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->contentTemplate('livehand-seo/overview/_index', [
                'cards' => $cards,
                'access' => $access,
                'summary' => Overview::summary($cards, $access),
                'hasWidget' => $dashboard->doesUserHaveWidget(OverviewWidget::class),
                'canAddWidget' => OverviewWidget::isSelectable(),
            ]);
    }

    public function addWidget(Dashboard $dashboard)
    {
        abort_unless(Plugin::canViewOverview(), 403);
        if (!$dashboard->doesUserHaveWidget(OverviewWidget::class)) {
            abort_unless(OverviewWidget::isSelectable(), 403);
            abort_unless($dashboard->saveWidget($dashboard->createWidget(OverviewWidget::class)), 422);
        }

        return redirect(Url::cpUrl('dashboard'))->with('success', Text::t('Added the SEO overview to your dashboard.'));
    }
}
