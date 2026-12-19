<?php

namespace livehand\seo\web\twig;

use Craft;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;

/**
 * Registers the `seo` global for front-end templates: `{{ seo.head }}`,
 * and `livehandSeo`, the same thing under a name no other plugin uses.
 */
class Extension extends AbstractExtension implements GlobalsInterface
{
    public function getGlobals(): array
    {
        $variable = new SeoVariable();
        $globals = ['livehandSeo' => $variable];
        // SEO by Ether's getSeoField() takes a `seo` variable before the
        // page's field, so ours would hide every page's Ether values (and
        // Ether would fall back to the site name) while a site moves over.
        if (!self::etherEnabled()) {
            $globals['seo'] = $variable;
        }

        return $globals;
    }

    private static function etherEnabled(): bool
    {
        $plugin = Craft::$app->getPlugins()->getPlugin('seo');

        return $plugin !== null && str_starts_with($plugin::class, 'ether\\');
    }
}
