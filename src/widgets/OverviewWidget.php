<?php

namespace livehand\seo\widgets;

use Craft;
use craft\base\Widget;
use craft\web\View;
use livehand\seo\helpers\SearchAccess;
use livehand\seo\Plugin;
use livehand\seo\services\Overview;

/**
 * Dashboard widget: the overview's headline, what to do next and each area's
 * status in one line, with a link to LiveHand → Overview. Uses what the
 * overview cached, so it costs nothing extra on most dashboard visits.
 */
class OverviewWidget extends Widget
{
    public static function displayName(): string
    {
        return Craft::t('livehand-seo', 'SEO overview');
    }

    public static function icon(): ?string
    {
        return 'gauge';
    }

    public static function isSelectable(): bool
    {
        $user = Craft::$app->getUser()->getIdentity();

        return parent::isSelectable() && $user !== null && Overview::canView($user);
    }

    protected static function allowMultipleInstances(): bool
    {
        return false;
    }

    /** Whether the current user's dashboard already has it. */
    public static function isOnDashboard(): bool
    {
        foreach (Craft::$app->getDashboard()->getAllWidgets() as $widget) {
            if ($widget instanceof self) {
                return true;
            }
        }

        return false;
    }

    public function getTitle(): ?string
    {
        return Plugin::getInstance()->productName();
    }

    public function getBodyHtml(): ?string
    {
        $user = Craft::$app->getUser()->getIdentity();
        if ($user === null || !Overview::canView($user)) {
            return Craft::t('livehand-seo', 'You don’t have permission to see the SEO overview.');
        }
        ['cards' => $cards, 'next' => $next] = Plugin::getInstance()->getOverview()->state($user);
        $access = SearchAccess::note();

        return Craft::$app->getView()->renderTemplate('livehand-seo/_widgets/overview', [
            'cards' => $cards,
            'next' => $next,
            'access' => $access,
            'summary' => Overview::summary($cards, $access),
        ], View::TEMPLATE_MODE_CP);
    }
}
