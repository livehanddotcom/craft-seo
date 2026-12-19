<?php

declare(strict_types=1);

namespace livehand\seo\helpers;

use Craft;
use craft\helpers\UrlHelper;
use craft\models\Site;

/**
 * The site breadcrumb every per-site screen uses: Craft's own site menu,
 * with "All sites" first on screens that can show every site at once.
 */
final class SiteMenu
{
    /**
     * @param Site[] $sites The sites to offer.
     * @param array{param?: string, allSites?: bool, path?: callable(Site): string} $options
     *        param: the query parameter that picks the site (forSite on filter screens, so
     *        Craft's own ?site= on control panel links doesn't change the filter);
     *        allSites: offer "All sites" first, chosen when $selected is null;
     *        path: for screens with the site in the path (Site files, a site's defaults),
     *        the path for each site, instead of a query parameter.
     * @return array<string, mixed>|null The crumb, or null when there's nothing to choose between.
     */
    public static function crumb(array $sites, ?Site $selected, array $options = []): ?array
    {
        $param = $options['param'] ?? 'forSite';
        $allSites = $options['allSites'] ?? false;
        $path = $options['path'] ?? null;
        $sites = array_values($sites);
        if (count($sites) < 2) {
            return null;
        }

        $request = Craft::$app->getRequest();
        $currentPath = $request->getPathInfo();
        // Paging and Craft's own site parameter don't carry over to another site.
        $params = $request->getQueryParamsWithoutPath();
        unset($params['fresh'], $params['page'], $params['site'], $params[$param]);

        $url = static function(?Site $site) use ($path, $currentPath, $param, $params): string {
            if ($site !== null && $path !== null) {
                return UrlHelper::cpUrl($path($site), $params);
            }

            return UrlHelper::cpUrl($currentPath, ($site !== null ? [$param => $site->handle] : []) + $params);
        };

        $items = [];
        if ($allSites) {
            $items[] = [
                'label' => Craft::t('livehand-seo', 'All sites'),
                'url' => $url(null),
                'selected' => $selected === null,
            ];
        }

        $byGroup = [];
        foreach ($sites as $site) {
            $byGroup[$site->groupId][] = $site;
        }
        $groups = Craft::$app->getSites()->getAllGroups();
        $headings = count($byGroup) > 1;
        foreach ($groups as $group) {
            $siteItems = array_map(static fn(Site $site): array => [
                'label' => Craft::t('site', $site->getName()),
                'url' => $url($site),
                'selected' => $site->id === $selected?->id,
                'attributes' => ['data' => ['site-id' => $site->id]],
            ], $byGroup[$group->id] ?? []);
            if ($siteItems === []) {
                continue;
            }
            if ($headings) {
                $items[] = ['heading' => Craft::t('site', $group->getName()), 'items' => $siteItems];
            } else {
                array_push($items, ...$siteItems);
            }
        }

        return [
            'id' => 'site-crumb',
            'icon' => 'world',
            'iconAltText' => Craft::t('app', 'Site'),
            'label' => $selected !== null ? Craft::t('site', $selected->getName()) : Craft::t('livehand-seo', 'All sites'),
            'menu' => ['label' => Craft::t('app', 'Select site'), 'items' => $items],
        ];
    }
}
