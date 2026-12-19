<?php

namespace livehand\seo\helpers;

use Craft;
use craft\errors\SiteNotFoundException;
use craft\models\Site;

/**
 * Looks up sites that may be gone. Craft's getSiteByUid() throws for a UID
 * it doesn't know, and settings can outlive the site they name.
 */
final class Sites
{
    /** The site with this UID, disabled ones included, or null when there's none. */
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
}
