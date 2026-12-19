<?php

namespace livehand\seo\services;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\models\Section;
use craft\models\Site;
use DateTimeImmutable;
use DateTimeZone;
use livehand\seo\db\Table;
use livehand\seo\engine\Sitemap\NewsArticle;
use livehand\seo\engine\Sitemap\NewsSitemap as NewsRules;
use livehand\seo\engine\Sitemap\SitemapFile;
use livehand\seo\engine\Sitemap\SitemapRow;
use livehand\seo\engine\Sitemap\SitemapXml;
use livehand\seo\Feature;
use livehand\seo\Plugin;
use yii\base\Component;

/**
 * The Google News sitemap: /sitemaps/news.xml, listing the articles of the
 * chosen sections first published in the last two days.
 *
 * Served from the sitemap rows the save pipeline already stores (URL, title,
 * post date), so a news article is listed exactly when its page is in the
 * sitemap: live, indexable, its own canonical. Cached with the site's other
 * sitemap files.
 */
class NewsSitemap extends Component
{
    /**
     * In project config: livehandSeo.newsSitemap: {sections: [sectionUid], names?: {siteUid: name}}.
     * A name is the publication's name as Google News shows it, per site;
     * without one, a site uses its identity's name, else the site's name.
     */
    public const CONFIG_KEY = 'livehandSeo.newsSitemap';

    /** /sitemaps/news.xml */
    public const PATH = 'sitemaps/news.xml';

    public function registerProjectConfigHandlers(): void
    {
        $invalidate = static fn() => Plugin::getInstance()->getSitemaps()->invalidateAll();
        Craft::$app->getProjectConfig()
            ->onAdd(self::CONFIG_KEY, $invalidate)
            ->onUpdate(self::CONFIG_KEY, $invalidate)
            ->onRemove(self::CONFIG_KEY, $invalidate);
    }

    /**
     * The settings as stored, sections that no longer exist dropped.
     *
     * @return array{sections: list<string>, names: array<string, string>} names by site UID
     */
    public function settings(): array
    {
        $stored = Craft::$app->getProjectConfig()->get(self::CONFIG_KEY);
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

    /**
     * Saves the news sections and the publication names. Unknown sections,
     * singles and sites are dropped; nothing set removes the setting.
     *
     * @param array<array-key, mixed> $sectionUids
     * @param array<array-key, mixed> $names publication names by site UID; blank ones are dropped
     */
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

        $projectConfig = Craft::$app->getProjectConfig();
        if ($sections === [] && $names === []) {
            $projectConfig->remove(self::CONFIG_KEY, 'Remove the Google News sitemap settings');

            return;
        }
        $projectConfig->set(self::CONFIG_KEY, array_filter(['sections' => $sections, 'names' => $names]), 'Update the Google News sitemap settings');
    }

    /**
     * Names by the UID of a site that exists, trimmed, blank ones dropped.
     *
     * @param array<array-key, mixed> $names
     * @return array<string, string>
     */
    private static function names(array $names): array
    {
        // Looked up in a list: getSiteByUid() throws for a UID it doesn't know.
        $siteUids = array_flip(array_map(static fn(Site $site): string => $site->uid, Craft::$app->getSites()->getAllSites(true)));
        $clean = [];
        foreach ($names as $siteUid => $name) {
            $name = is_string($name) ? mb_substr(trim($name), 0, 255) : '';
            if ($name !== '' && is_string($siteUid) && isset($siteUids[$siteUid])) {
                $clean[$siteUid] = $name;
            }
        }

        return $clean;
    }

    /**
     * Sections that can be news: channels and structures with URLs in some
     * site. A single is one page, not a stream of articles.
     *
     * @return list<Section>
     */
    public function candidateSections(): array
    {
        return array_values(array_filter(
            Craft::$app->getEntries()->getAllSections(),
            static fn(Section $section): bool => self::canBeNews($section),
        ));
    }

    /**
     * The chosen sections with URLs in this site; none means the site has
     * no news sitemap.
     *
     * @return list<Section>
     */
    public function sectionsFor(Site $site): array
    {
        if (!$this->available()) {
            return [];
        }
        $sections = [];
        foreach ($this->settings()['sections'] as $uid) {
            $section = self::section($uid);
            $siteSettings = $section?->getSiteSettings()[$site->id] ?? null;
            if ($section !== null && $siteSettings !== null && $siteSettings->hasUrls) {
                $sections[] = $section;
            }
        }

        return $sections;
    }

    public function isActive(Site $site): bool
    {
        return $this->sectionsFor($site) !== [];
    }

    /** The publication name Google News should see for this site: set here, else the default. */
    public function publicationName(Site $site): string
    {
        return $this->settings()['names'][$site->uid] ?? $this->defaultName($site);
    }

    /** A site's publication name when none is set: its identity's name, else the site's. */
    public function defaultName(Site $site): string
    {
        $identity = Plugin::getInstance()->getIdentity()->forSite($site);

        return $identity !== null && $identity->name !== '' ? $identity->name : (string)Craft::t('site', $site->getName());
    }

    public function url(Site $site): string
    {
        return UrlHelper::siteUrl(self::PATH, null, null, $site->id);
    }

    /**
     * The articles listed right now: live pages in the news sections first
     * published in the last two days, newest first, at most 1,000.
     *
     * @return list<NewsArticle>
     */
    public function articles(Site $site): array
    {
        $sections = $this->sectionsFor($site);
        if ($sections === []) {
            return [];
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $sitemaps = Plugin::getInstance()->getSitemaps();
        $results = (new Query())
            ->select(['row', 'title', 'postDate'])
            ->from(Table::SITEMAP_ROWS)
            ->where([
                'siteId' => $site->id,
                'groupKey' => array_map(static fn(Section $section): string => 'section:' . $section->uid, $sections),
            ])
            ->andWhere(['>=', 'postDate', Db::prepareDateForDb(NewsRules::cutoff($now))])
            ->andWhere($sitemaps->liveCondition())
            ->orderBy(['postDate' => SORT_DESC, 'elementId' => SORT_DESC])
            ->limit(NewsRules::MAX_ARTICLES)
            ->all();

        $articles = [];
        foreach ($results as $result) {
            $data = is_string($result['row']) ? Json::decodeIfJson($result['row']) : $result['row'];
            $row = is_array($data) ? SitemapRow::fromArray($data) : null;
            $title = trim((string)$result['title']);
            if ($row === null || $title === '' || !is_string($result['postDate'])) {
                continue;
            }
            $articles[] = new NewsArticle($row->loc, $title, new DateTimeImmutable($result['postDate'], new DateTimeZone('UTC')));
        }

        return NewsRules::select($articles, $now);
    }

    /** The news sitemap, or null when this site has none. */
    public function xml(Site $site): ?string
    {
        if (!$this->isActive($site)) {
            return null;
        }

        return Plugin::getInstance()->getSitemaps()->cached($site, 'news', fn(): string => (new SitemapXml())->news(
            $this->articles($site),
            $this->publicationName($site),
            NewsRules::language($site->language),
        ));
    }

    /** The news sitemap's entry in the site's sitemap index, if it has one. */
    public function indexFile(Site $site): ?SitemapFile
    {
        if (!$this->isActive($site)) {
            return null;
        }
        $articles = $this->articles($site);

        return new SitemapFile($this->url($site), $articles !== [] ? $articles[0]->publicationDate : null);
    }

    /** The edition includes it. */
    public function available(): bool
    {
        return Plugin::getInstance()->hasFeature(Feature::NewsSitemap);
    }

    private static function section(string $uid): ?Section
    {
        return Craft::$app->getEntries()->getSectionByUid($uid);
    }

    private static function canBeNews(Section $section): bool
    {
        if ($section->type === Section::TYPE_SINGLE) {
            return false;
        }
        foreach ($section->getSiteSettings() as $siteSettings) {
            if ($siteSettings->hasUrls) {
                return true;
            }
        }

        return false;
    }
}
