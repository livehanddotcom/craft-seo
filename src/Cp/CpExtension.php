<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Plugin;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;
use Twig\TwigFunction;

/**
 * Control panel templates only: `livehandSeoName`, what the nav item is
 * called (an agency’s name for it, else LiveHand SEO), for breadcrumbs and text;
 * `livehandSeoEvidence`, the AI features' evidence labels;
 * `livehandSeoSiteCrumb()`, the site breadcrumb menu (Cp\SiteMenu).
 */
class CpExtension extends AbstractExtension implements GlobalsInterface
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('livehandSeoAssetSelect', static function (array $config): string {
                $config['elementType'] = \CraftCms\Cms\Asset\Elements\Asset::class;
                return \CraftCms\Cms\Cp\FormFields::elementSelectFieldHtml($config);
            }, ['is_safe' => ['html']]),
            new TwigFunction('livehandSeoSiteCrumb', [SiteMenu::class, 'crumb']),
        ];
    }

    public function getGlobals(): array
    {
        $plugin = Plugin::getInstance();

        return [
            'livehandSeoName' => $plugin->productName(),
            'livehandSeoProduct' => $plugin->productName(),
            // AI features' evidence badges (templates/_evidence.twig).
            'livehandSeoEvidence' => AiEvidence::all(),
        ];
    }
}
