<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Site\Data\Site;
use LiveHand\Seo\Publishing\Files;

final class Sitemaps
{
    public const CUSTOM_CONFIG_KEY = 'livehandSeo.sitemaps';

    private static function listenerKey(int $siteId): string
    {
        return 'livehand-seo:sitemap:urls:'.$siteId;
    }

    public function invalidate(int $siteId): void
    {
        \Illuminate\Support\Facades\Cache::forget(self::listenerKey($siteId));
    }

    /** Only the module-supplied rows are cached. Project config is read live. */
    public function registeredUrls(Site $site): array
    {
        if (!app('events')->hasListeners(\LiveHand\Seo\Publishing\RegisterSitemapUrlsEvent::class)) {
            return [];
        }
        return \Illuminate\Support\Facades\Cache::remember(self::listenerKey($site->id), 3600, static function () use ($site) {
            $event = new \LiveHand\Seo\Publishing\RegisterSitemapUrlsEvent($site);
            event($event);
            $entries = [];
            // Listeners can append untyped values to this public array.
            /** @var mixed $item */
            foreach ($event->urls as $item) {
                if (!is_array($item) || !is_string($item['url'] ?? null)) {
                    continue;
                }
                $date = $item['lastmod'] ?? null;
                $entries[] = [
                    'url' => $item['url'],
                    'lastmod' => $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : (is_string($date) ? $date : ''),
                ];
            }

            return $entries;
        });
    }

    public function custom(string $siteUid): array
    {
        $stored = app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class)->get(self::CUSTOM_CONFIG_KEY . '.' . $siteUid);

        return [
            'urls' => self::entries(is_array($stored) ? ($stored['urls'] ?? []) : []),
            'sitemaps' => self::entries(is_array($stored) ? ($stored['sitemaps'] ?? []) : []),
        ];
    }

    public function saveCustom(string $siteUid, array $urls, array $sitemaps): void
    {
        $value = array_filter(['urls' => self::entries($urls), 'sitemaps' => self::entries($sitemaps)]);
        $projectConfig = app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class);
        $path = self::CUSTOM_CONFIG_KEY . '.' . $siteUid;
        if ($value === []) {
            $projectConfig->remove($path, 'Remove custom sitemap URLs');
            if (empty($projectConfig->get(self::CUSTOM_CONFIG_KEY))) {
                $projectConfig->remove(self::CUSTOM_CONFIG_KEY);
            }
        } else {
            $projectConfig->set($path, $value, 'Update custom sitemap URLs');
        }
    }

    public static function entries(array $rows): array
    {
        $entries = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $url = is_string($row['url'] ?? null) ? trim($row['url']) : '';
            $lastmod = is_string($row['lastmod'] ?? null) ? trim($row['lastmod']) : '';
            if ($url === '' && $lastmod === '') {
                continue;
            }
            $entries[] = $lastmod !== '' ? ['url' => $url, 'lastmod' => $lastmod] : ['url' => $url];
        }

        return $entries;
    }

    /** @return list<array{key: string, name: string, label: string, sectionId: ?int, count: int, pages: int, lastModified: ?\DateTime, urls: list<string>}> */
    public function groups(Site $site): array
    {
        return array_map(static fn (array $group) => [
            'key' => $group['key'],
            'name' => $group['name'],
            'label' => $group['label'],
            'sectionId' => $group['section']?->id,
            'count' => $group['count'],
            'pages' => count($group['urls']),
            'lastModified' => Dates::local($group['lastModified']),
            'urls' => $group['urls'],
        ], app(Files::class)->groups($site));
    }

    /**
     * What the sitemap says about some pages of a section.
     *
     * @return list<array{elementId: int, url: string, lastModified: ?\DateTime, languages: list<string>, hasImage: bool, videos: int}>
     */
    public function rows(Site $site, ?int $sectionId, int $offset, int $limit): array
    {
        $rows = [];
        foreach (app(Files::class)->pages($site, $sectionId, $offset, $limit) as $page) {
            preg_match_all('/ hreflang="([^"]+)"/', $page->sitemap, $languages);
            $rows[] = [
                'elementId' => (int)$page->elementId,
                'url' => $page->url,
                'lastModified' => Dates::local($page->lastModified),
                'languages' => $languages[1],
                'hasImage' => str_contains($page->sitemap, '<image:image>'),
                'videos' => substr_count($page->sitemap, '<video:video>'),
            ];
        }

        return $rows;
    }
}
