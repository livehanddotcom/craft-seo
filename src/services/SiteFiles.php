<?php

namespace livehand\seo\services;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\web\View;
use DateTime;
use livehand\seo\db\Table;
use livehand\seo\engine\SiteFiles\SecurityTxt;
use livehand\seo\engine\SiteFiles\SiteFile;
use livehand\seo\Feature;
use livehand\seo\Plugin;
use yii\base\Component;
use yii\caching\TagDependency;

/**
 * ads.txt, app-ads.txt, security.txt and humans.txt: text people enter per
 * site, served at the root of the site's host. Stored as content (a
 * table), so they can be changed on production.
 *
 * A file is only routed once some site has it, so a site's own template
 * or file with that name keeps working until then.
 */
class SiteFiles extends Component
{
    private const CACHE_KEY = 'livehand-seo:site-files';

    /** The edition includes them. */
    public function available(): bool
    {
        return Plugin::getInstance()->hasFeature(Feature::SiteFiles);
    }

    /** The text as entered ('' when there's none); for security.txt, see security(). */
    public function content(Site $site, SiteFile $file): string
    {
        $content = (new Query())
            ->select(['content'])
            ->from(Table::SITE_FILES)
            ->where(['siteId' => $site->id, 'name' => $file->value])
            ->scalar();

        return is_string($content) ? $content : '';
    }

    public function security(Site $site): SecurityTxt
    {
        $data = Json::decodeIfJson($this->content($site, SiteFile::Security));

        return is_array($data) ? SecurityTxt::fromArray($data) : new SecurityTxt();
    }

    /** Saves a file's text; blank removes the file. */
    public function save(Site $site, SiteFile $file, string $content): void
    {
        // One kind of line ending, and a final newline, as the specs expect.
        $content = trim(str_replace(["\r\n", "\r"], "\n", $content));
        $this->store($site, $file, $content !== '' ? $content . "\n" : '');
    }

    /** Saves security.txt's fields (validate first with SecurityTxt::errors()); empty removes the file. */
    public function saveSecurity(Site $site, SecurityTxt $security): void
    {
        $this->store($site, SiteFile::Security, $security->isEmpty() ? '' : Json::encode($security->toArray()));
    }

    /** The file as served, or null when the site has none. */
    public function text(Site $site, SiteFile $file): ?string
    {
        if ($file === SiteFile::Security) {
            $security = $this->security($site);

            return $security->isEmpty() ? null : $security->text($this->url($site, $file));
        }
        $content = $this->content($site, $file);

        return $content !== '' ? $content : null;
    }

    /** Where it's served for this site. */
    public function url(Site $site, SiteFile $file): string
    {
        return UrlHelper::siteUrl($file->path(), null, null, $site->id);
    }

    /**
     * Whether the site sits at the root of its host. Crawlers and scanners
     * only look there, so a site at /de/ can't have these files.
     */
    public function isAtHostRoot(Site $site): bool
    {
        $path = parse_url((string)$site->getBaseUrl(), PHP_URL_PATH);

        return !is_string($path) || trim($path, '/') === '';
    }

    /**
     * Files a site has (any site when null), by name: what gets routed. Cached until a save.
     *
     * @return list<SiteFile>
     */
    public function servedFiles(?int $siteId = null): array
    {
        $cache = Craft::$app->getCache();
        // Its own key: the cached shape changed from a list of names.
        $rows = $cache->get(self::CACHE_KEY . ':by-site');
        if (!is_array($rows)) {
            $rows = (new Query())
                ->select(['siteId', 'name'])
                ->distinct()
                ->from(Table::SITE_FILES)
                ->all();
            $cache->set(self::CACHE_KEY . ':by-site', $rows, 0, new TagDependency(['tags' => [self::CACHE_KEY]]));
        }
        $names = [];
        foreach ($rows as $row) {
            if (is_array($row) && is_string($row['name'] ?? null) && ($siteId === null || (int)($row['siteId'] ?? 0) === $siteId)) {
                $names[$row['name']] = true;
            }
        }

        return array_values(array_filter(array_map(static fn(string $name): ?SiteFile => SiteFile::tryFrom($name), array_keys($names))));
    }

    /** A file in the web root with the same path, which the web server serves instead. */
    public function physicalFile(SiteFile $file): ?string
    {
        $path = Craft::getAlias('@webroot/' . $file->path(), false);

        return is_string($path) && is_file($path) ? $path : null;
    }

    /** Whether the site's templates have one, which ours hides once it's routed. */
    public function hasTemplate(SiteFile $file): bool
    {
        return Craft::$app->getView()->doesTemplateExist($file->path(), View::TEMPLATE_MODE_SITE);
    }

    private function store(Site $site, SiteFile $file, string $content): void
    {
        $where = ['siteId' => $site->id, 'name' => $file->value];
        if ($content === '') {
            Db::delete(Table::SITE_FILES, $where);
        } else {
            $now = Db::prepareDateForDb(new DateTime());
            Db::upsert(Table::SITE_FILES, $where + ['content' => $content, 'dateCreated' => $now, 'dateUpdated' => $now], ['content' => $content, 'dateUpdated' => $now]);
        }
        TagDependency::invalidate(Craft::$app->getCache(), self::CACHE_KEY);
    }
}
