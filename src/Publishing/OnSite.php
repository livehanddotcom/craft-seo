<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use Closure;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;

/** Works as if on a page of a site, whose routes and templates can be its own. See Visitor for making pages. */
final class OnSite
{
    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public static function run(Site $site, Closure $work): mixed
    {
        $sites = app(Sites::class);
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
