<?php

declare(strict_types=1);

namespace LiveHand\Seo;

use CraftCms\Cms\Dashboard\Widgets\Widget;
use CraftCms\Cms\View\TemplateMode;
use LiveHand\Seo\Cp\Overview;
use LiveHand\Seo\Cp\SearchAccess;
use LiveHand\Seo\Cp\Text;

final class OverviewWidget extends Widget
{
    public static function displayName(): string
    {
        return Text::t('SEO overview');
    }

    public static function icon(): string
    {
        return 'gauge';
    }

    public function getTitle(): string
    {
        return Plugin::getInstance()->productName();
    }

    protected static function allowMultipleInstances(): bool
    {
        return false;
    }

    public static function isSelectable(): bool
    {
        return Plugin::canViewOverview() && parent::isSelectable();
    }

    public function component(): ?string
    {
        return Plugin::canViewOverview() ? 'craft:html-widget' : null;
    }

    public function props(): array
    {
        if (!Plugin::canViewOverview()) {
            return [];
        }

        $access = SearchAccess::note();
        ['cards' => $cards, 'next' => $next] = (new Overview())->state($access);

        return ['html' => \CraftCms\Cms\template('livehand-seo/_widgets/overview',
            ['cards' => $cards, 'next' => $next, 'access' => $access, 'summary' => Overview::summary($cards, $access)], TemplateMode::Cp)];
    }
}
