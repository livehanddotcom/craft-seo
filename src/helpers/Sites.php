<?php

namespace livehand\seo\helpers;

use Craft;
use craft\errors\SiteNotFoundException;
use craft\models\Site;

final class Sites
{
    /**
     * The site with this UID, disabled ones included, or null when there's
     * none. Craft's getSiteByUid() throws for a UID it doesn't know, and
     * settings can outlive the site they name.
     */
    public static function byUid(?string $uid): ?Site
    {
        if ($uid === null || $uid === '') {
            return null;
        }
        try {
            return Craft::$app->getSites()->getSiteByUid($uid, true);
        } catch (SiteNotFoundException) {
            return null;
        }
    }

    /**
     * Does something as if on a site's page (routes and templates can be per
     * site), then puts the current site back.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function on(Site $site, callable $work): mixed
    {
        $sites = Craft::$app->getSites();
        $current = $sites->getCurrentSite();
        if ((int)$current->id === (int)$site->id) {
            return $work();
        }
        $sites->setCurrentSite($site);
        try {
            return $work();
        } finally {
            $sites->setCurrentSite($current);
        }
    }
}
