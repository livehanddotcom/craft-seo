<?php

namespace livehand\seo\services;

use Craft;
use craft\base\Element;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Json;
use craft\models\Section;
use craft\models\Site;
use craft\web\View;
use livehand\seo\db\Table;
use livehand\seo\engine\Document\SeoDocument;
use livehand\seo\engine\Llms\LlmsFullTxtWriter;
use livehand\seo\jobs\BuildLlmsFull;
use livehand\seo\engine\Llms\LlmsGroup;
use livehand\seo\engine\Llms\LlmsLink;
use livehand\seo\engine\Llms\LlmsSectionSettings;
use livehand\seo\engine\Llms\LlmsSettings;
use livehand\seo\engine\Llms\LlmsTxt;
use livehand\seo\engine\Llms\LlmsTxtBuilder;
use livehand\seo\engine\Llms\LlmsTxtWriter;
use livehand\seo\engine\Llms\PageOrder;
use livehand\seo\Feature;
use livehand\seo\Plugin;
use yii\base\Component;
use yii\db\Expression;
use yii\caching\TagDependency;
use livehand\seo\helpers\FailSafe;

/**
 * llms.txt: a Markdown summary of each site and its main pages for AI
 * tools (https://llmstxt.org/), served at the site's own address
 * (/llms.txt, /de/llms.txt).
 *
 * The settings live in Project Config, per site, so they deploy with code:
 *
 *   livehandSeo.llms.sites.{siteUid}: { mode, summary, details, sections, linksTitle, links, custom }
 *
 * A built file lists the pages the site's sitemap lists (indexable, canonical
 * to themselves, live), one section per group of pages: Craft sections,
 * with all singles together, and category groups. It's cached with the
 * sitemap, so saving a page or reaching a scheduled date updates it.
 *
 * llms-full.txt has the same title, summary and pages (those its sections
 * list), each page in full, as its Markdown version (see Markdown). It has
 * a switch of its own, off until someone turns it on.
 */
class Llms extends Component
{
    public const CONFIG_KEY = 'livehandSeo.llms';

    /** The group of every single section in a site. */
    public const SINGLES_KEY = 'singles';

    public function settings(Site $site): LlmsSettings
    {
        $value = Craft::$app->getProjectConfig()->get(self::configPath($site));

        return LlmsSettings::fromArray(is_array($value) ? $value : []);
    }

    public function save(Site $site, LlmsSettings $settings): void
    {
        $projectConfig = Craft::$app->getProjectConfig();
        $message = "Update llms.txt for “{$site->handle}”";
        $data = $settings->toArray();
        if ($data !== []) {
            $projectConfig->set(self::configPath($site), $data, $message);

            return;
        }

        // Nothing set: remove the site's entry, and parents it leaves empty,
        // so no empty YAML file stays behind.
        $path = self::configPath($site);
        $projectConfig->remove($path, $message);
        while (($dot = strrpos($path, '.')) !== false && ($path = substr($path, 0, $dot)) !== 'livehandSeo') {
            if ($projectConfig->get($path) !== []) {
                break;
            }
            $projectConfig->remove($path, $message);
        }
    }

    /** The llms.txt served for the site. */
    public function llmsTxt(Site $site): string
    {
        $settings = $this->settings($site);
        if ($settings->isCustom()) {
            return LlmsTxtWriter::custom($settings->custom);
        }

        // The groups are part of the key, so renaming or deleting a section
        // shows at once.
        $groups = array_map(static fn(array $g): array => [$g['name'], $g['count']], $this->groups($site));
        $key = 'llms:' . hash('sha256', Json::encode([$settings->toArray(), $this->siteName($site), $groups]));

        return (string)Plugin::getInstance()->getSitemaps()->cached($site, $key, fn(): string => $this->build($site, $settings));
    }

    /** The file built from these settings (custom text ignored), uncached, for the CP preview. */
    public function build(Site $site, LlmsSettings $settings): string
    {
        $available = $this->groups($site);
        $groups = [];
        foreach ($settings->arrange(array_keys($available)) as $section) {
            if ($section->include) {
                $groups[] = new LlmsGroup($section->key, $available[$section->key]['name'], $this->pages($site, $section, $available[$section->key]));
            }
        }

        return LlmsTxtWriter::write($this->file($site, $settings, $groups));
    }

    /**
     * The llms-full.txt served for the site. Writing every page as Markdown
     * takes a while on a big site, so it's never done while a visitor waits
     * if it can be helped: after a page changes, the previous file is served
     * and a background job writes the new one. Only a change to the file's
     * settings (sections or fields left out, the site name), a page in it
     * that may no longer be published, or no file yet, builds it right away,
     * one request at a time.
     *
     * Returns '' when it can't be served now: another request is still
     * writing it, or it couldn't be checked that its pages may be published.
     */
    public function llmsFullTxt(Site $site): string
    {
        return FailSafe::run('checking published text', fn() => $this->isFullServing($site) ? $this->readFull($site) : '', '');
    }

    /** Shared across translations. This does not evict any sitemap. */
    public static function invalidateFull(): void
    {
        TagDependency::invalidate(Craft::$app->getCache(), self::FULL_TAG);
    }

    private function current(array $snapshot): bool
    {
        return time() < $snapshot['until'] && !$snapshot['dependency']->isChanged(Craft::$app->getCache());
    }

    private function readFull(Site $site): string
    {
        Plugin::getInstance()->getSitemaps()->flushStale();
        $cache = Craft::$app->getCache();
        $stored = $cache->get(self::FULL_KEY . $site->id);
        $settingsKey = $this->fullSettingsKey($site);
        $isFresh = isset($stored['build']) && $this->current($stored);
        if (isset($stored['build']) && ($stored['settings'] ?? null) === $settingsKey && is_string($stored['value'] ?? null)
            && ($isFresh || $this->mayServeStale($site, $stored))) {
            if (!$isFresh) {
                // At most every FULL_MIN_INTERVAL: a store whose stock moves
                // all day doesn't rewrite every page's Markdown each time.
                $delay = max(0, (int)($stored['builtAt'] ?? 0) + self::FULL_MIN_INTERVAL - time());
                // Once until it runs, however many requests come in meanwhile.
                if ($cache->add(self::FULL_KEY . "queued:{$site->id}", 1, 900 + $delay)) {
                    Craft::$app->getQueue()->delay($delay)->push(new BuildLlmsFull(['siteId' => (int)$site->id]));
                }
            }

            return $stored['value'];
        }

        $mutex = Craft::$app->getMutex();
        $lock = self::FULL_KEY . $site->id;
        if (!$mutex->acquire($lock, 30)) {
            return '';
        }
        try {
            // Built by the request that held the lock?
            $stored = $cache->get(self::FULL_KEY . $site->id);
            if (isset($stored['build']) && $stored['settings'] === $settingsKey && $this->current($stored)) {
                return $stored['value'];
            }

            return $this->rebuildFull((int)$site->id, $site);
        } finally {
            $mutex->release($lock);
        }
    }

    /** @return list<string> Sites where the handwritten index replaces the automatic list. */
    public function handwrittenSites(): array
    {
        $names = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if ($site->hasUrls && $this->settings($site)->isCustom()) {
                $names[] = $site->getName();
            }
        }

        return $names;
    }

    /** Whether llms-full.txt is enabled, optionally for one site. */
    public function isFullServing(?Site $site = null): bool
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();

        return $settings->llmsTxtEnabled && $settings->llmsFullTxt && $plugin->hasFeature(Feature::LlmsTxt) && $plugin->hasFeature(Feature::LlmsFullTxt)
            && ($site === null || !$this->settings($site)->isCustom());
    }

    /**
     * Whether an out-of-date file may be served while the next one is
     * written: every page in it may still be published, and it hasn't
     * waited long (a queue that isn't running would never replace it).
     * Looked at once after each change, not on every request.
     *
     * @param array<array-key, mixed> $stored
     */
    private function mayServeStale(Site $site, array $stored): bool
    {
        $cache = Craft::$app->getCache();
        $sinceKey = self::FULL_KEY . "since:{$site->id}";
        $cache->add($sinceKey, time(), self::FULL_SECONDS);
        if (time() - (int)$cache->get($sinceKey) > self::FULL_MAX_STALE) {
            return false;
        }

        return $this->isStillPublic($site, $stored);
    }

    /**
     * Whether every page in this build of the file may still be published,
     * looked at once after each change.
     *
     * @param array<array-key, mixed> $stored
     */
    private function isStillPublic(Site $site, array $stored, bool $retry = true): bool
    {
        $cache = Craft::$app->getCache();
        // A check of one file can never vouch for a different build.
        $key = self::FULL_KEY . 'checked:' . $stored['build'];
        $checked = $cache->get($key);
        if (is_array($checked) && $this->current($checked)) {
            return true;
        }
        $maps = Plugin::getInstance()->getSitemaps();
        $dependency = $maps->fileDependency($site, self::FULL_TAG);
        [$allowed] = $this->publishable($site, array_keys($stored['pages']), $stored);
        if (count($allowed) !== count($stored['pages'])) {
            return false;
        }
        $checked = ['dependency' => $dependency, 'until' => $this->validUntil($site, $allowed)];
        if (!$this->current($checked)) {
            // A save could have withdrawn a page we already read. Try once
            // more so an unrelated edit needn't interrupt the download.
            return $retry && $this->isStillPublic($site, $stored, false);
        }
        $cache->set($key, $checked, self::FULL_MAX_STALE);

        return true;
    }

    /** A new expiry can be earlier than the one currently in the sitemap. */
    private function validUntil(Site $site, array $pages): int
    {
        $until = time() + Plugin::getInstance()->getSitemaps()->cacheDuration($site);
        foreach ($pages as $page) {
            if (isset($page->expiryDate)) {
                $until = min($until, $page->expiryDate->getTimestamp());
            }
        }

        return $until;
    }

    /**
     * Those of the pages that have a Markdown version, in the same order,
     * and their stored documents.
     *
     * @param list<int> $elementIds
     * @return array{0: list<Element>, 1: array<string, SeoDocument|null>}
     */
    private function publishable(Site $site, array $elementIds, ?array $previous = null): array
    {
        $plugin = Plugin::getInstance();
        $byId = [];
        foreach ($plugin->getDocuments()->findPages(array_map(static fn(int $id): array => [$id, (int)$site->id], $elementIds)) as $element) {
            $byId[(int)$element->id] = $element;
        }
        // As stored, in one query: hasMarkdown() leaves out hidden pages.
        $documents = $plugin->getDocuments()->documents(array_values($byId), false, resolveMissing: false);
        $pages = [];
        foreach ($elementIds as $elementId) {
            $element = $byId[$elementId] ?? null;
            $document = $documents["{$elementId}:{$site->id}"] ?? null;
            $updated = $element?->dateUpdated?->getTimestamp();
            // An edit in the build's second might look unchanged.
            $changed = !$previous || !$updated || $updated >= $previous['started']
                || ($previous['pages'][$elementId] ?? null) !== $updated;
            if ($element && $document && $plugin->getMarkdown()->hasMarkdown($element, $document, $changed)) {
                $pages[] = $element;
            }
        }

        return [$pages, $documents];
    }

    /**
     * Builds and stores the site's llms-full.txt (see llmsFullTxt()).
     * Returns '' if a page in it was withdrawn while it was written.
     */
    public function rebuildFull(int $siteId, ?Site $site): string
    {
        $cache = Craft::$app->getCache();
        $cache->delete(self::FULL_KEY . "queued:{$siteId}");
        if ($site === null || !$this->isFullServing($site)) {
            return '';
        }
        // The dependency belongs to the bytes it covers. A failure cannot
        // freshen an older file, and a concurrent save invalidates this one.
        $started = time();
        $dependency = Plugin::getInstance()->getSitemaps()->fileDependency($site, self::FULL_TAG);
        $settings = $this->fullSettingsKey($site);
        [$value, $pages, $until] = $this->buildFull($site, $this->settings($site));
        $record = compact('value', 'pages', 'dependency', 'settings', 'started', 'until') + [
            'build' => bin2hex(random_bytes(16)),
            'builtAt' => time(),
        ];
        // Stored even if something was saved meanwhile: its own dependency
        // makes it out of date already, so its pages are checked before it's
        // served. Thrown away, it would never be replaced on a busy site.
        $cache->set(self::FULL_KEY . $siteId, $record, self::FULL_SECONDS);
        $cache->delete(self::FULL_KEY . "since:{$siteId}");
        if ($settings !== $this->fullSettingsKey($site)) {
            return '';
        }

        return $this->current($record) || $this->isStillPublic($site, $record) ? $value : '';
    }

    /** What, when it changes, makes the stored file wrong rather than out of date. */
    private function fullSettingsKey(Site $site): string
    {
        $plugin = Plugin::getInstance();

        return hash('sha256', Json::encode([
            $this->settings($site)->toArray(),
            $this->siteName($site),
            // What may be published: fields, and types of pages left out or paywalled.
            $plugin->getFullText()->version(),
            $plugin->getDefaults()->fullTextRules(),
            $plugin->getCrawl()->robotsHeaderRules()->toArray(),
            // Pages are written by the plugin's Markdown code.
            $plugin->getVersion(),
        ]));
    }

    private const FULL_KEY = 'livehand-seo:llms-full:';
    private const FULL_TAG = 'livehand-seo:public-text';
    /** Seconds between background rebuilds, at least. */
    private const FULL_MIN_INTERVAL = 900;
    /** How long an out-of-date file is served at most, when the job that replaces it doesn't run. */
    private const FULL_MAX_STALE = 3600;
    /** Kept a week at most; a file nobody asks for goes. */
    private const FULL_SECONDS = 604800;

    /**
     * llms-full.txt from these settings, uncached.
     *
     * @return array{0: string, 1: array<int, int|null>, 2: int} file, update times by page, expiry
     */
    public function buildFull(Site $site, LlmsSettings $settings): array
    {
        $available = $this->groups($site);
        $pages = [];
        foreach ($settings->arrange(array_keys($available)) as $section) {
            if ($section->include) {
                array_push($pages, ...$this->pickPages($site, $section, $available[$section->key]));
            }
        }

        [$listed, $documents] = $this->publishable($site, array_values(array_unique($pages)));
        // Pages crawlers asked for as Markdown are written already.
        $written = array_values(Plugin::getInstance()->getMarkdown()->pages($listed, $documents));

        $times = [];
        foreach ($listed as $page) {
            $times[(int)$page->id] = $page->dateUpdated?->getTimestamp();
        }

        return [
            LlmsFullTxtWriter::write($this->file($site, $settings, []), $written),
            $times,
            $this->validUntil($site, $listed),
        ];
    }

    /** @param list<LlmsGroup> $groups */
    private function file(Site $site, LlmsSettings $settings, array $groups): LlmsTxt
    {
        return LlmsTxtBuilder::build(
            $settings,
            $this->siteName($site),
            $groups,
            $this->homeDescription($site),
            Craft::t('livehand-seo', 'More', [], $site->language),
        );
    }

    /**
     * The groups of pages the site's sitemap lists, keyed by group key, in
     * the order new ones are offered: singles, sections, category groups,
     * then other element types.
     *
     * @return array<string, array{name: string, count: int, keys: list<string>, structureId: ?int}>
     */
    public function groups(Site $site): array
    {
        $singles = ['name' => Craft::t('livehand-seo', 'Main pages', [], $site->language), 'count' => 0, 'keys' => [], 'structureId' => null];
        $sections = $categories = $others = [];
        foreach (Plugin::getInstance()->getSitemaps()->groups($site) as $group) {
            [$kind, $uid] = explode(':', $group['key'], 2) + [1 => ''];
            $entry = ['name' => $group['label'], 'count' => $group['count'], 'keys' => [$group['key']], 'structureId' => null];
            if ($kind === 'section') {
                $section = Craft::$app->getEntries()->getSectionByUid($uid);
                if ($section?->type === Section::TYPE_SINGLE) {
                    $singles['count'] += $group['count'];
                    $singles['keys'][] = $group['key'];
                    continue;
                }
                $entry['structureId'] = $section?->type === Section::TYPE_STRUCTURE ? $section->structureId : null;
                $sections[$group['key']] = $entry;
            } elseif ($kind === 'categoryGroup') {
                $entry['structureId'] = Craft::$app->getCategories()->getGroupByUid($uid)?->structureId;
                $categories[$group['key']] = $entry;
            } else {
                $others[$group['key']] = $entry;
            }
        }

        $byName = static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']);
        uasort($sections, $byName);
        uasort($categories, $byName);
        uasort($others, $byName);

        return ($singles['keys'] !== [] ? [self::SINGLES_KEY => $singles] : []) + $sections + $categories + $others;
    }

    /**
     * The pages of one group, as its settings pick and order them. Each
     * links to the page's canonical URL with its title, and its
     * description as notes.
     *
     * @param array{name: string, count: int, keys: list<string>, structureId: ?int} $group from groups()
     * @return list<LlmsLink>
     */
    public function pages(Site $site, LlmsSectionSettings $section, array $group): array
    {
        $elementIds = $this->pickPages($site, $section, $group);
        if ($elementIds === []) {
            return [];
        }

        $results = (new Query())
            ->select(['r.elementId', 'r.row', 'r.title', 'd.document'])
            ->from(['r' => Table::SITEMAP_ROWS])
            ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[r.elementId]]')
            ->leftJoin(['d' => Table::DOCUMENTS], '[[d.elementId]] = [[r.elementId]] AND [[d.siteId]] = [[r.siteId]]')
            ->where(['r.siteId' => $site->id, 'r.elementId' => $elementIds, 'e.dateDeleted' => null])
            ->indexBy('elementId')
            ->all();

        $links = [];
        foreach ($elementIds as $elementId) {
            $result = $results[$elementId] ?? null;
            if ($result === null) {
                continue;
            }
            $row = self::decode($result['row']);
            $url = is_string($row['loc'] ?? null) ? $row['loc'] : '';
            if ($url === '') {
                continue;
            }
            $document = Documents::unpackDocumentData($result['document']) ?? [];
            $description = is_string($document['description'] ?? null) ? $document['description'] : '';
            $links[] = new LlmsLink((string)($result['title'] ?? ''), $url, $description);
        }

        return $links;
    }

    /**
     * The IDs of one group's pages, as its settings pick and order them.
     *
     * @param array{name: string, count: int, keys: list<string>, structureId: ?int} $group from groups()
     * @return list<int>
     */
    private function pickPages(Site $site, LlmsSectionSettings $section, array $group): array
    {
        // Pick the pages from the sitemap rows, joining only what the order
        // needs, then load just those. Sorting whole rows (or Craft's
        // element rows, which hold all content) takes seconds in a section
        // of 100,000 pages.
        $pick = (new Query())
            ->select(['r.elementId'])
            ->from(['r' => Table::SITEMAP_ROWS])
            ->where(['r.siteId' => $site->id, 'r.groupKey' => $group['keys']])
            ->andWhere(Plugin::getInstance()->getSitemaps()->liveCondition('r'))
            ->limit($section->safeLimit());

        $order = $section->order;
        if ($order === PageOrder::Auto && $section->key === self::SINGLES_KEY) {
            // The home page first, then by title.
            $pick
                ->innerJoin(['es' => CraftTable::ELEMENTS_SITES], '[[es.elementId]] = [[r.elementId]] AND [[es.siteId]] = [[r.siteId]]')
                ->orderBy([new Expression("CASE WHEN [[es.uri]] = '__home__' THEN 0 ELSE 1 END, [[r.title]], [[r.elementId]]")]);
        } elseif ($order === PageOrder::Auto && $group['structureId'] !== null) {
            $pick
                ->leftJoin(['se' => CraftTable::STRUCTUREELEMENTS], ['and', '[[se.elementId]] = [[r.elementId]]', ['se.structureId' => $group['structureId']]])
                ->orderBy([new Expression('[[se.lft]], [[r.elementId]]')]);
        } elseif ($order === PageOrder::Title) {
            $pick->orderBy(['r.title' => SORT_ASC, 'r.elementId' => SORT_ASC]);
        } else {
            $pick
                ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[r.elementId]]')
                ->orderBy([new Expression('COALESCE([[r.postDate]], [[e.dateCreated]]) DESC, [[r.elementId]] DESC')]);
        }

        return array_map('intval', $pick->column());
    }

    /** The summary used when the settings have none: the home page's description. */
    public function homeDescription(Site $site): string
    {
        $document = (new Query())
            ->select(['d.document'])
            ->from(['es' => CraftTable::ELEMENTS_SITES])
            ->innerJoin(['d' => Table::DOCUMENTS], '[[d.elementId]] = [[es.elementId]] AND [[d.siteId]] = [[es.siteId]]')
            ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[es.elementId]]')
            ->where(['es.siteId' => $site->id, 'es.uri' => '__home__', 'e.dateDeleted' => null])
            ->scalar();
        $data = Documents::unpackDocumentData($document) ?? [];

        return is_string($data['description'] ?? null) ? $data['description'] : '';
    }

    /** The file's title: the site name used in titles. */
    public function siteName(Site $site): string
    {
        return Plugin::getInstance()->getDefaults()->siteName($site);
    }

    /** An llms.txt file in the web root (or the site's folder in it), which the web server serves instead of ours. */
    public function physicalFile(Site $site): ?string
    {
        $path = parse_url((string)$site->getBaseUrl(), PHP_URL_PATH);
        $folder = is_string($path) ? trim($path, '/') : '';
        $file = Craft::getAlias('@webroot/' . ($folder !== '' ? $folder . '/' : '') . 'llms.txt', false);
        if (!is_string($file) || !is_file($file)) {
            return null;
        }

        return $file;
    }

    /** Whether the site's templates have an llms.txt, which ours replaces while it's on. */
    public function hasTemplate(): bool
    {
        return Craft::$app->getView()->doesTemplateExist('llms.txt', View::TEMPLATE_MODE_SITE);
    }

    private static function configPath(Site $site): string
    {
        return self::CONFIG_KEY . '.sites.' . $site->uid;
    }

    /** @return array<array-key, mixed> */
    private static function decode(mixed $value): array
    {
        $data = is_string($value) ? Json::decodeIfJson($value) : $value;

        return is_array($data) ? $data : [];
    }
}
