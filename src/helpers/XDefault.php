<?php

namespace livehand\seo\helpers;

use craft\models\Site;
use livehand\seo\Plugin;

/**
 * Which site's pages are the hreflang x-default (Settings::$xDefaultSites).
 * hreflang links only join sites in one site group, so it's chosen per group:
 * a site of the group, none, or (by default) the primary site when the group
 * has it.
 */
final class XDefault
{
    public const NONE = 'none';

    public static function isXDefault(Site $site): bool
    {
        $group = $site->getGroup();
        $chosen = Plugin::getInstance()->getSettings()->xDefaultSites[(string)$group->uid] ?? '';
        if ($chosen === self::NONE) {
            return false;
        }
        // A site since deleted, or moved to another group, no longer counts.
        $chosenSite = Sites::byUid($chosen);
        if ($chosenSite !== null && (int)$chosenSite->groupId === (int)$group->id) {
            return $chosen === $site->uid;
        }

        return (bool)$site->primary;
    }
}
