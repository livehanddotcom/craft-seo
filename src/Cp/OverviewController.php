<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Dashboard\Dashboard;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Url;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Engine\Setup\GetFound as Steps;
use LiveHand\Seo\OverviewWidget;
use LiveHand\Seo\Plugin;

final class OverviewController extends Screen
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
        ['cards' => $cards, 'next' => $next, 'getFound' => $getFound] = (new Overview())->state($access);

        return $this->screen(Text::t('Overview'))
            ->contentTemplate('livehand-seo/overview/_index', [
                'cards' => $cards,
                'next' => $next,
                'access' => $access,
                'summary' => Overview::summary($cards, $access),
                'getFound' => $getFound,
                'hasWidget' => $dashboard->doesUserHaveWidget(OverviewWidget::class),
                'canAddWidget' => OverviewWidget::isSelectable(),
            ]);
    }

    /** Marks a step on the "Get found" list as done, or as not done yet. */
    public function mark(GetFound $getFound)
    {
        Gate::authorize(Plugin::PERMISSION_DEFAULTS);
        $host = Input::text($this->required('host'));
        $step = Input::text($this->required('step'));
        // The step may just have left the list: AI crawlers can come back at any time.
        abort_unless(isset($getFound->lists()[$host]) && Steps::has($step), 400, 'Unknown host or step');
        $isDone = (bool)request()->input('done');
        $getFound->mark($host, $step, $isDone);
        $message = $isDone ? Text::t('Marked as done.') : Text::t('Back on the list.');

        return request()->expectsJson()
            ? $this->asSuccess($message)
            : $this->redirect('livehand/seo/overview#get-found')->with('success', $message);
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
