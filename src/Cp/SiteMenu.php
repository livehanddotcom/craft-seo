<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Site\Data\Site;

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

        $request = request();
        $currentPath = ltrim(\Illuminate\Support\Str::after($request->path(), '/livehand/'), '/');
        $currentPath = 'livehand/'.$currentPath;
        // Paging and Craft's own site parameter don't carry over to another site.
        $params = $request->query();
        unset($params['fresh'], $params['page'], $params['site'], $params[$param]);

        $url = static function(?Site $site) use ($path, $currentPath, $param, $params): string {
            if ($site !== null && $path !== null) {
                return Url::cpUrl($path($site), $params);
            }

            return Url::cpUrl($currentPath, ($site !== null ? [$param => $site->handle] : []) + $params);
        };

        $items = [];
        if ($allSites) {
            $items[] = [
                'label' => Text::t('All sites'),
                'href' => $url(null),
                'selected' => $selected === null,
            ];
        }

        $byGroup = [];
        foreach ($sites as $site) {
            $byGroup[$site->groupId][] = $site;
        }
        $groups = app(\CraftCms\Cms\Site\SiteGroups::class)->getAllGroups();
        $headings = count($byGroup) > 1;
        foreach ($groups as $group) {
            $siteItems = array_map(static fn(Site $site): array => [
                'label' => Text::name($site->getName()),
                'href' => $url($site),
                'selected' => $site->id === $selected?->id,
                'linkAttributes' => ['data-site-id' => $site->id],
            ], $byGroup[$group->id] ?? []);
            if ($siteItems === []) {
                continue;
            }
            if ($headings) {
                $items[] = ['group' => true, 'label' => Text::name($group->getName()), 'items' => $siteItems];
            } else {
                array_push($items, ...$siteItems);
            }
        }

        return [
            'id' => 'site-crumb',
            'icon' => 'world',
            'ariaLabel' => \CraftCms\Cms\t('Site'),
            'label' => $selected !== null ? Text::name($selected->getName()) : Text::t('All sites'),
            'items' => $items,
        ];
    }
}
