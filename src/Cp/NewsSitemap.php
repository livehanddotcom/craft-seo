<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Section\Sections;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Enums\SectionType;
use LiveHand\Seo\Publishing\Documents;

final class NewsSitemap
{
    public const CONFIG_KEY = 'livehandSeo.newsSitemap';

    public function settings(): array
    {
        $stored = app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class)->get(self::CONFIG_KEY);
        $stored = is_array($stored) ? $stored : [];
        $sections = [];
        foreach ((array)($stored['sections'] ?? []) as $uid) {
            if (is_string($uid) && self::section($uid) !== null) {
                $sections[] = $uid;
            }
        }

        return [
            'sections' => array_values(array_unique($sections)),
            'names' => self::names(is_array($stored['names'] ?? null) ? $stored['names'] : []),
        ];
    }

    public function save(array $sectionUids, array $names = []): void
    {
        $sections = [];
        foreach ($sectionUids as $uid) {
            if (is_string($uid) && ($section = self::section($uid)) !== null && self::canBeNews($section)) {
                $sections[] = $uid;
            }
        }
        $sections = array_values(array_unique($sections));
        sort($sections);
        $names = self::names($names);
        ksort($names);

        $projectConfig = app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class);
        if ($sections === [] && $names === []) {
            $projectConfig->remove(self::CONFIG_KEY, 'Remove the Google News sitemap settings');

            return;
        }
        $projectConfig->set(self::CONFIG_KEY, array_filter(['sections' => $sections, 'names' => $names]), 'Update the Google News sitemap settings');
    }

    private static function names(array $names): array
    {
        // Looked up in a list: getSiteByUid() throws for a UID it doesn't know.
        $siteUids = array_flip(array_map(static fn(Site $site): string => $site->uid, app(\CraftCms\Cms\Site\Sites::class)->getAllSites(true)->all()));
        $clean = [];
        foreach ($names as $siteUid => $name) {
            $name = is_string($name) ? mb_substr(trim($name), 0, 255) : '';
            if ($name !== '' && is_string($siteUid) && isset($siteUids[$siteUid])) {
                $clean[$siteUid] = $name;
            }
        }

        return $clean;
    }

    public function candidateSections(): array
    {
        return array_values(array_filter(
            app(\CraftCms\Cms\Section\Sections::class)->getAllSections()->all(),
            static fn(Section $section): bool => self::canBeNews($section),
        ));
    }

    public function defaultName(Site $site): string
    {
        $identity = app(Documents::class)->identity($site);

        return $identity !== null && $identity->name !== '' ? $identity->name : Text::name($site->getName());
    }

    private static function section(string $uid): ?Section
    {
        return app(Sections::class)->getSectionByUid($uid);
    }

    private static function canBeNews(Section $section): bool
    {
        if ($section->type === SectionType::Single) {
            return false;
        }
        foreach ($section->getSiteSettings() as $siteSettings) {
            if ($siteSettings->hasUrls) {
                return true;
            }
        }

        return false;
    }

    public function url(Site $site): string
    {
        return rtrim($site->getBaseUrl(), '/').'/sitemaps/news.xml';
    }
}
