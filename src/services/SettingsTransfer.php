<?php

namespace livehand\seo\services;

use Craft;
use craft\base\Component;
use craft\elements\Asset;
use craft\helpers\Json;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\models\FieldLayout;
use craft\models\Site;
use Illuminate\Support\Arr;
use livehand\seo\engine\Crawl\CrawlPolicy;
use livehand\seo\engine\Crawl\RobotsHeaderRules;
use livehand\seo\engine\Llms\LlmsSettings;
use livehand\seo\engine\SiteFiles\SecurityTxt;
use livehand\seo\engine\SiteFiles\SiteFile;
use livehand\seo\engine\Sitemap\CustomUrls;
use livehand\seo\Feature;
use livehand\seo\models\Settings;
use livehand\seo\helpers\XDefault;
use livehand\seo\helpers\Sites;
use livehand\seo\Plugin;
use livehand\seo\sources\PageSource;
use livehand\seo\sources\PageSources;

/**
 * Settings export and import, for starter kits and moving a setup between
 * projects: plugin settings, defaults, identities, crawler and robots.txt
 * rules, robots headers, llms.txt, full text's fields, custom sitemap URLs, the Google News
 * sitemap and site files. Redirects, the 404 log and pages' own SEO stay out.
 *
 * Project config keys things by UID, which differs between projects, so
 * the file names them by handle instead (site groups by name, assets by
 * volume and path), and an import looks them up again. What the file has
 * for a thing replaces what's set here for it; what it doesn't mention is
 * left alone. Values are checked as their screens check them: one that
 * fails is left out, with a note.
 */
class SettingsTransfer extends Component
{
    public const FORMAT = 'livehand-seo-settings';
    public const VERSION = 1;
    public const MAX_BYTES = 5_000_000;

    /** Plugin settings that belong to one install (IndexNow's key proves ownership of a host). */
    private const LOCAL_SETTINGS = ['indexNowKey'];

    public const STATUS_ADD = 'add';
    public const STATUS_CHANGE = 'change';
    public const STATUS_SAME = 'same';
    public const STATUS_SKIP = 'skip';

    /**
     * Everything this install's settings say, by handle.
     *
     * @return array<string, mixed>
     */
    public function export(): array
    {
        $plugin = Plugin::getInstance();
        $defaults = $plugin->getDefaults();
        $projectConfig = Craft::$app->getProjectConfig();

        $settings = $plugin->getSettings()->toArray();
        foreach (self::LOCAL_SETTINGS as $key) {
            unset($settings[$key]);
        }
        // Site groups by name and sites by handle, like the rest of the file.
        $settings['xDefaultSites'] = self::xDefaultsByName($settings['xDefaultSites'] ?? []);
        $data = [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exportedAt' => (new \DateTimeImmutable())->format(DATE_ATOM),
            'pluginVersion' => $plugin->getVersion(),
            'settings' => $settings,
        ];

        $crawl = $projectConfig->get(Crawl::CONFIG_KEY);
        if (is_array($crawl) && $crawl !== []) {
            $data['crawl'] = $crawl;
        }
        $headers = $projectConfig->get(Crawl::HEADERS_KEY);
        if (is_array($headers) && $headers !== []) {
            ksort($headers);
            $data['robotsHeaders'] = RobotsHeaderRules::rows(array_values($headers));
        }

        $fullText = $plugin->getFullText()->toHandles();
        if ($fullText !== []) {
            $data['fullText'] = $fullText;
        }

        $news = $plugin->getNewsSitemap()->settings();
        $newsSections = [];
        foreach ($news['sections'] as $uid) {
            $handle = Craft::$app->getEntries()->getSectionByUid($uid)?->handle;
            if ($handle !== null) {
                $newsSections[] = $handle;
            }
        }
        $newsNames = [];
        foreach ($news['names'] as $siteUid => $name) {
            $handle = self::siteByUid($siteUid)?->handle;
            if ($handle !== null) {
                $newsNames[$handle] = $name;
            }
        }
        if ($newsSections !== [] || $newsNames !== []) {
            $data['newsSitemap'] = array_filter(['sections' => $newsSections, 'names' => $newsNames]);
        }

        $siteFiles = $plugin->getSiteFiles();
        foreach (Craft::$app->getSites()->getAllSites(true) as $site) {
            $entry = [];
            $siteDefaults = self::assetsToRefs($defaults->getSiteDefaults($site->uid), ['ogImage']);
            if ($siteDefaults !== []) {
                $entry['defaults'] = $siteDefaults;
            }
            // What this site sets differently for entry types and groups, by handle.
            $typeDefaults = self::siteOverridesByHandle($defaults->allSiteOverrides()[$site->uid] ?? []);
            if ($typeDefaults !== []) {
                $entry['typeDefaults'] = $typeDefaults;
            }
            $llms = $plugin->getLlms()->settings($site)->toArray();
            if ($llms !== []) {
                $entry['llms'] = self::translateLlmsKeys($llms, self::groupKeyToHandle(...));
            }
            $custom = array_filter($plugin->getSitemaps()->custom($site->uid));
            if ($custom !== []) {
                $entry['sitemaps'] = $custom;
            }
            $files = [];
            foreach (SiteFile::cases() as $file) {
                if ($file === SiteFile::Security) {
                    $security = $siteFiles->security($site);
                    if (!$security->isEmpty()) {
                        $files[$file->value] = $security->toInput();
                    }
                    continue;
                }
                $content = $siteFiles->content($site, $file);
                if ($content !== '') {
                    $files[$file->value] = $content;
                }
            }
            if ($files !== []) {
                $entry['files'] = $files;
            }
            if ($entry !== []) {
                $data['sites'][$site->handle] = $entry;
            }
        }

        foreach (Craft::$app->getSites()->getAllGroups() as $group) {
            $identity = $projectConfig->get(Identity::CONFIG_KEY . '.' . $group->uid);
            if (is_array($identity) && $identity !== []) {
                $data['identities'][(string)$group->getName(false)] = self::assetsToRefs($identity, ['logo']);
            }
        }

        foreach (Craft::$app->getEntries()->getAllEntryTypes() as $entryType) {
            $values = self::assetsToRefs($defaults->getEntryTypeDefaults($entryType->uid), ['ogImage']);
            if ($values !== []) {
                $data['entryTypes'][$entryType->handle] = $values;
            }
        }
        foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
            $values = self::assetsToRefs($defaults->getCategoryGroupDefaults($group->uid), ['ogImage']);
            if ($values !== []) {
                $data['categoryGroups'][$group->handle] = $values;
            }
        }
        foreach (PageSources::active() as $source) {
            foreach ($source->groups() as $group) {
                $values = self::assetsToRefs($defaults->getGroupDefaults($source, $group->uid), ['ogImage']);
                if ($values !== []) {
                    $data['groups'][$source->configKey()][$group->handle] = $values;
                }
            }
        }

        return $data;
    }

    /** The export as the file's text. */
    public function exportJson(): string
    {
        return Json::encode($this->export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /**
     * A file's contents, if it's an export this version can read.
     *
     * @return array{0: array<string, mixed>|null, 1: string|null} the file, or the reason it can't be read
     */
    public static function parse(string $json): array
    {
        if (strlen($json) > self::MAX_BYTES) {
            return [null, Craft::t('livehand-seo', 'The file is larger than {size} MB.', ['size' => self::MAX_BYTES / 1_000_000])];
        }
        try {
            $data = Json::decode($json);
        } catch (\Throwable) {
            $data = null;
        }
        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT) {
            return [null, Craft::t('livehand-seo', 'This isn’t a LiveHand SEO settings export.')];
        }
        if (!is_int($data['version'] ?? null) || $data['version'] > self::VERSION) {
            return [null, Craft::t('livehand-seo', 'This export is from a newer version of LiveHand SEO. Update the plugin, then import it.')];
        }

        return [$data, null];
    }

    /**
     * What importing the file does, thing by thing; saved too when $apply.
     *
     * @param array<string, mixed> $file
     * @return list<array{area: string, target: string, status: string, notes: list<string>}>
     */
    public function import(array $file, bool $apply): array
    {
        $plugin = Plugin::getInstance();
        $defaults = $plugin->getDefaults();
        $items = [];
        $add = function(string $area, string $target, string $status, array $notes = []) use (&$items): void {
            $items[] = ['area' => $area, 'target' => $target, 'status' => $status, 'notes' => array_values($notes)];
        };
        $areaSettings = Craft::t('livehand-seo', 'Plugin settings');
        $areaDefaults = Craft::t('livehand-seo', 'SEO defaults');

        // Plugin settings: the keys the file has, checked by the settings model.
        if (is_array($file['settings'] ?? null)) {
            $current = $plugin->getSettings();
            $values = array_diff_key(array_intersect_key($file['settings'], $current->getAttributes()), array_flip(self::LOCAL_SETTINGS));
            $notes = [];
            if (array_key_exists('xDefaultSites', $values)) {
                [$values['xDefaultSites'], $skipped] = self::xDefaultsByUid(is_array($values['xDefaultSites']) ? $values['xDefaultSites'] : [], $current->xDefaultSites);
                foreach ($skipped as $name) {
                    $notes[] = Craft::t('livehand-seo', 'x-default for “{group}”: no such site group or site here. Left as it is.', ['group' => $name]);
                }
            }
            $model = new Settings();
            $model->setAttributes(array_merge($current->getAttributes(), $values), false);
            if (!$model->validate()) {
                foreach ($model->getErrors() as $key => $messages) {
                    $notes[] = $key . ': ' . reset($messages) . ' ' . Craft::t('livehand-seo', 'Left as it is.');
                    unset($values[$key]);
                }
            }
            $changed = array_filter($values, fn($value, $key) => $value != $current->$key, ARRAY_FILTER_USE_BOTH);
            $add($areaSettings, Craft::t('livehand-seo', 'Settings'), $changed === [] ? self::STATUS_SAME : self::STATUS_CHANGE, $notes);
            if ($apply && $changed !== []) {
                // Craft stores only the keys it's given, so merge into what's stored.
                $stored = Craft::$app->getProjectConfig()->get('plugins.' . $plugin->handle . '.settings');
                Craft::$app->getPlugins()->savePluginSettings($plugin, array_merge(is_array($stored) ? $stored : [], $changed));
            }
        }

        // Crawlers & AI.
        if (is_array($file['crawl'] ?? null)) {
            $crawl = $plugin->getCrawl();
            $policy = CrawlPolicy::fromArray($file['crawl']);
            $extra = is_string($file['crawl']['extraRules'] ?? null) ? $file['crawl']['extraRules'] : '';
            $same = $policy->toArray() == $crawl->policy()->toArray() && trim($extra) === $crawl->extraRules();
            $add(Craft::t('livehand-seo', 'Crawlers & AI'), Craft::t('livehand-seo', 'AI crawlers and robots.txt rules'), $same ? self::STATUS_SAME : self::STATUS_CHANGE);
            if ($apply && !$same) {
                $crawl->save($policy, $extra);
            }
        }

        if (is_array($file['robotsHeaders'] ?? null)) {
            $area = Craft::t('livehand-seo', 'Crawlers & AI');
            $target = Craft::t('livehand-seo', 'Robots headers');
            if (!$plugin->hasFeature(Feature::XRobotsTagRules)) {
                $add($area, $target, self::STATUS_SKIP, [Craft::t('livehand-seo', 'Not in this edition.')]);
            } else {
                $notes = [];
                foreach (RobotsHeaderRules::errors($file['robotsHeaders']) as $i => $rowErrors) {
                    $notes[] = Craft::t('livehand-seo', 'Rule {n}: {message} Left out.', ['n' => $i + 1, 'message' => implode(' ', $rowErrors)]);
                }
                $rows = RobotsHeaderRules::fromArray($file['robotsHeaders'])->toArray();
                $current = $plugin->getCrawl()->robotsHeaderRules()->toArray();
                $add($area, $target, $rows == $current ? self::STATUS_SAME : ($current === [] ? self::STATUS_ADD : self::STATUS_CHANGE), $notes);
                if ($apply && $rows != $current) {
                    $plugin->getCrawl()->saveRobotsHeaders($rows);
                }
            }
        }

        // Which fields full text is made from, by handle.
        if (is_array($file['fullText'] ?? null)) {
            $area = Craft::t('livehand-seo', 'Full text for AI tools');
            $target = Craft::t('livehand-seo', 'Fields to publish');
            if (!$plugin->hasFeature(Feature::MarkdownEndpoints) && !$plugin->hasFeature(Feature::LlmsFullTxt)) {
                $add($area, $target, self::STATUS_SKIP, [Craft::t('livehand-seo', 'Not in this edition.')]);
            } else {
                $fullText = $plugin->getFullText();
                [$choices, $missing] = $fullText->fromHandles($file['fullText']);
                $notes = array_map(static fn(string $key): string => Craft::t('livehand-seo', '{name} isn’t here. Left out.', ['name' => $key]), $missing);
                $types = $fullText->types();
                foreach ($choices as $uid => $selected) {
                    $names = array_column(array_filter($types[$uid]['fields'], static fn(array $field): bool => in_array($field['handle'], $selected, true)), 'name');
                    $notes[] = Craft::t('livehand-seo', '{type} — {fields}', [
                        'type' => $types[$uid]['name'],
                        'fields' => implode(', ', $names) ?: Craft::t('livehand-seo', 'No fields'),
                    ]);
                }
                $notes[] = Craft::t('livehand-seo', 'Types missing from this file keep their current choices.');
                $current = $fullText->choices();
                $choices = array_merge($current, $choices);
                // Compared as they'd be saved: what's stored can still name a type that's been deleted.
                $version = static fn(array $c): string => $fullText->withChoices($c, static fn(): string => $fullText->version());
                $same = $version($choices) === $version($current);
                $add($area, $target, $same ? self::STATUS_SAME : ($current === [] ? self::STATUS_ADD : self::STATUS_CHANGE), $notes);
                if ($apply && !$same) {
                    $fullText->save($choices);
                }
            }
        }

        // Site groups' identities.
        $identity = $plugin->getIdentity();
        foreach (is_array($file['identities'] ?? null) ? $file['identities'] : [] as $name => $config) {
            $area = Craft::t('livehand-seo', 'Identity');
            $group = null;
            foreach (Craft::$app->getSites()->getAllGroups() as $candidate) {
                if ((string)$candidate->getName(false) === (string)$name) {
                    $group = $candidate;
                    break;
                }
            }
            if ($group === null || !is_array($config)) {
                $add($area, (string)$name, self::STATUS_SKIP, [Craft::t('livehand-seo', 'No site group with this name here.')]);
                continue;
            }
            $notes = [];
            $posted = $config;
            $posted['sameAs'] = implode("\n", is_array($config['sameAs'] ?? null) ? $config['sameAs'] : []);
            $posted['logo'] = null;
            if (isset($config['logo'])) {
                $logo = self::refToAsset($config['logo']);
                if ($logo === null) {
                    $notes[] = Craft::t('livehand-seo', 'Logo: {asset} isn’t here. Left out.', ['asset' => self::refLabel($config['logo'])]);
                } else {
                    $posted['logo'] = $logo->id;
                }
            }
            [$clean, $errors] = $identity::clean($posted);
            foreach ($errors as $key => $message) {
                unset($clean[$key], $clean['address'][$key]);
                $notes[] = $message . ' ' . Craft::t('livehand-seo', 'Left out.');
            }
            $current = Craft::$app->getProjectConfig()->get(Identity::CONFIG_KEY . '.' . $group->uid);
            $status = !is_array($current) || $current === [] ? self::STATUS_ADD : ($clean == $current ? self::STATUS_SAME : self::STATUS_CHANGE);
            $add($area, (string)$group->getName(), $status, $notes);
            if ($apply && $status !== self::STATUS_SAME) {
                $identity->save($group, $clean);
            }
        }

        // Defaults, by site, entry type, category group and other plugins' groups.
        foreach (is_array($file['sites'] ?? null) ? $file['sites'] : [] as $handle => $entry) {
            $site = Craft::$app->getSites()->getSiteByHandle((string)$handle, true);
            if ($site === null || !is_array($entry)) {
                $add(Craft::t('livehand-seo', 'Sites'), (string)$handle, self::STATUS_SKIP, [Craft::t('livehand-seo', 'No site with this handle here.')]);
                continue;
            }
            if (is_array($entry['defaults'] ?? null)) {
                $this->importDefaults(
                    $add, $apply, $areaDefaults, Craft::t('livehand-seo', 'Site: {name}', ['name' => $site->getName()]), $entry['defaults'], null,
                    $defaults->getSiteDefaults($site->uid),
                    fn(array $values) => $defaults->saveSiteDefaults($site->uid, $values),
                );
            }
            foreach (is_array($entry['typeDefaults'] ?? null) ? $entry['typeDefaults'] : [] as $kind => $types) {
                foreach (is_array($types) ? $types : [] as $handle => $values) {
                    [$uid, $layout, $name] = self::typeByHandle((string)$kind, (string)$handle);
                    $target = Craft::t('livehand-seo', '{type} on {site}', ['type' => $name ?? (string)$handle, 'site' => $site->getName()]);
                    if ($uid === null || !is_array($values)) {
                        $add($areaDefaults, $target, self::STATUS_SKIP, [Craft::t('livehand-seo', 'Nothing with this handle here.')]);
                        continue;
                    }
                    $this->importDefaults(
                        $add, $apply, $areaDefaults, $target,
                        array_intersect_key($values, array_flip(Defaults::SITE_OVERRIDE_KEYS)), $layout,
                        $defaults->getSiteOverrides($site->uid, (string)$kind, $uid),
                        fn(array $clean) => $defaults->saveSiteOverrides($site->uid, (string)$kind, $uid, $clean),
                    );
                }
            }
            if (is_array($entry['llms'] ?? null)) {
                $this->importLlms($add, $apply, $site, $entry['llms']);
            }
            if (is_array($entry['sitemaps'] ?? null)) {
                $this->importCustomUrls($add, $apply, $site, $entry['sitemaps']);
            }
            if (is_array($entry['files'] ?? null)) {
                $this->importSiteFiles($add, $apply, $site, $entry['files']);
            }
        }

        foreach (is_array($file['entryTypes'] ?? null) ? $file['entryTypes'] : [] as $handle => $values) {
            $entryType = Craft::$app->getEntries()->getEntryTypeByHandle((string)$handle);
            $target = Craft::t('livehand-seo', 'Entry type: {name}', ['name' => $entryType?->name ?? $handle]);
            if ($entryType === null || !is_array($values)) {
                $add($areaDefaults, $target, self::STATUS_SKIP, [Craft::t('livehand-seo', 'No entry type with this handle here.')]);
                continue;
            }
            $this->importDefaults(
                $add, $apply, $areaDefaults, $target, $values, $entryType->getFieldLayout(),
                $defaults->getEntryTypeDefaults($entryType->uid),
                fn(array $clean) => $defaults->saveEntryTypeDefaults($entryType->uid, $clean),
            );
        }

        foreach (is_array($file['categoryGroups'] ?? null) ? $file['categoryGroups'] : [] as $handle => $values) {
            $group = Craft::$app->getCategories()->getGroupByHandle((string)$handle);
            $target = Craft::t('livehand-seo', 'Category group: {name}', ['name' => $group?->name ?? $handle]);
            if ($group === null || !is_array($values)) {
                $add($areaDefaults, $target, self::STATUS_SKIP, [Craft::t('livehand-seo', 'No category group with this handle here.')]);
                continue;
            }
            $this->importDefaults(
                $add, $apply, $areaDefaults, $target, $values, $group->getFieldLayout(),
                $defaults->getCategoryGroupDefaults($group->uid),
                fn(array $clean) => $defaults->saveCategoryGroupDefaults($group->uid, $clean),
            );
        }

        foreach (is_array($file['groups'] ?? null) ? $file['groups'] : [] as $configKey => $groups) {
            $source = null;
            foreach (PageSources::active() as $candidate) {
                if ($candidate->configKey() === $configKey) {
                    $source = $candidate;
                }
            }
            foreach (is_array($groups) ? $groups : [] as $handle => $values) {
                $group = $source?->groupByHandle((string)$handle);
                $target = $source !== null
                    ? $source->groupLabel() . ': ' . ($group?->name ?? $handle)
                    : $configKey . ': ' . $handle;
                if ($source === null || $group === null || !is_array($values)) {
                    $add($areaDefaults, $target, self::STATUS_SKIP, [$source === null
                        ? Craft::t('livehand-seo', 'The plugin these belong to isn’t installed here.')
                        : Craft::t('livehand-seo', 'Nothing with this handle here.')]);
                    continue;
                }
                $this->importDefaults(
                    $add, $apply, $areaDefaults, $target, $values, $source->fieldLayout($group),
                    $defaults->getGroupDefaults($source, $group->uid),
                    fn(array $clean) => $defaults->saveGroupDefaults($source, $group->uid, $clean),
                );
            }
        }

        // Google News sitemap: sections by handle, publication names by site handle.
        if (is_array($file['newsSitemap'] ?? null)) {
            $news = $plugin->getNewsSitemap();
            $area = Craft::t('livehand-seo', 'Sitemaps');
            $target = Craft::t('livehand-seo', 'Google News sitemap');
            if (!$news->available()) {
                $add($area, $target, self::STATUS_SKIP, [Craft::t('livehand-seo', 'Not in this edition.')]);
            } else {
                $notes = [];
                $sections = [];
                foreach ((array)($file['newsSitemap']['sections'] ?? []) as $handle) {
                    $section = Craft::$app->getEntries()->getSectionByHandle((string)$handle);
                    if ($section === null) {
                        $notes[] = Craft::t('livehand-seo', 'No section “{handle}” here. Left out.', ['handle' => $handle]);
                    } else {
                        $sections[] = $section->uid;
                    }
                }
                $names = [];
                foreach ((array)($file['newsSitemap']['names'] ?? []) as $handle => $name) {
                    $site = Craft::$app->getSites()->getSiteByHandle((string)$handle, true);
                    if ($site !== null && is_string($name)) {
                        $names[$site->uid] = $name;
                    }
                }
                $current = $news->settings();
                $same = $sections == $current['sections'] && $names == $current['names'];
                $add($area, $target, $same ? self::STATUS_SAME : ($current['sections'] === [] ? self::STATUS_ADD : self::STATUS_CHANGE), $notes);
                if ($apply && !$same) {
                    $news->save($sections, $names);
                }
            }
        }

        return $items;
    }

    /**
     * Counts of an import's things by status.
     *
     * @param list<array{status: string}> $items
     * @return array<string, int>
     */
    public static function counts(array $items): array
    {
        $counts = [self::STATUS_ADD => 0, self::STATUS_CHANGE => 0, self::STATUS_SAME => 0, self::STATUS_SKIP => 0];
        foreach ($items as $item) {
            $counts[$item['status']]++;
        }

        return $counts;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $current
     */
    private function importDefaults(callable $add, bool $apply, string $area, string $target, array $values, ?FieldLayout $layout, array $current, callable $save): void
    {
        $notes = [];
        if (isset($values['ogImage'])) {
            $asset = self::refToAsset($values['ogImage']);
            if ($asset === null) {
                $notes[] = Craft::t('livehand-seo', 'Social image: {asset} isn’t here. Left out.', ['asset' => self::refLabel($values['ogImage'])]);
                unset($values['ogImage']);
            } else {
                $values['ogImage'] = $asset->uid;
            }
        }
        foreach (Plugin::getInstance()->getDefaults()->validate($values, $layout) as $key => $message) {
            $notes[] = $key . ': ' . $message . ' ' . Craft::t('livehand-seo', 'Left out.');
            // Some are inside a list: "schemaLists.mainEntity".
            Arr::forget($values, $key);
        }
        // As Craft will store them, or an empty list would look like a change.
        $values = ProjectConfigHelper::cleanupConfig($values);
        $status = $current === [] ? self::STATUS_ADD : ($values == $current ? self::STATUS_SAME : self::STATUS_CHANGE);
        $add($area, $target, $status, $notes);
        if ($apply && $status !== self::STATUS_SAME) {
            $save($values);
        }
    }

    /**
     * One site's overrides keyed by type handle instead of UID.
     *
     * @param array<string, array<string, array<string, mixed>>> $kinds
     * @return array<string, array<string, array<string, mixed>>>
     */
    private static function siteOverridesByHandle(array $kinds): array
    {
        $out = [];
        foreach ($kinds as $kind => $types) {
            foreach ($types as $uid => $values) {
                $handle = match ($kind) {
                    Defaults::KIND_ENTRY_TYPES => Craft::$app->getEntries()->getEntryTypeByUid($uid)?->handle,
                    Defaults::KIND_CATEGORY_GROUPS => Craft::$app->getCategories()->getGroupByUid($uid)?->handle,
                    default => self::sourceByConfigKey($kind)?->groupByUid($uid)?->handle,
                };
                if ($handle !== null) {
                    $out[$kind][$handle] = self::assetsToRefs($values, ['ogImage']);
                }
            }
        }

        return $out;
    }

    /**
     * A type by kind and handle: its UID, field layout and name.
     *
     * @return array{0: string|null, 1: FieldLayout|null, 2: string|null}
     */
    private static function typeByHandle(string $kind, string $handle): array
    {
        if ($kind === Defaults::KIND_ENTRY_TYPES) {
            $type = Craft::$app->getEntries()->getEntryTypeByHandle($handle);

            return [$type?->uid, $type?->getFieldLayout(), $type?->name];
        }
        if ($kind === Defaults::KIND_CATEGORY_GROUPS) {
            $group = Craft::$app->getCategories()->getGroupByHandle($handle);

            return [$group?->uid, $group?->getFieldLayout(), $group?->name];
        }
        $source = self::sourceByConfigKey($kind);
        $group = $source?->groupByHandle($handle);

        return $group !== null && $source !== null ? [$group->uid, $source->fieldLayout($group), $group->name] : [null, null, null];
    }

    private static function sourceByConfigKey(string $configKey): ?PageSource
    {
        foreach (PageSources::active() as $source) {
            if ($source->configKey() === $configKey) {
                return $source;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $data */
    private function importLlms(callable $add, bool $apply, Site $site, array $data): void
    {
        $area = 'llms.txt';
        $target = (string)$site->getName();
        if (!Plugin::getInstance()->hasFeature(Feature::LlmsTxt)) {
            $add($area, $target, self::STATUS_SKIP, [Craft::t('livehand-seo', 'Not in this edition.')]);

            return;
        }
        $notes = [];
        $data = self::translateLlmsKeys($data, function(string $key) use (&$notes): ?string {
            $uidKey = self::groupKeyToUid($key);
            if ($uidKey === null) {
                $notes[] = Craft::t('livehand-seo', 'Section “{key}” isn’t here. Left out.', ['key' => $key]);
            }

            return $uidKey;
        });
        $settings = LlmsSettings::fromArray($data);
        $errors = $settings->validate();
        if ($errors !== []) {
            foreach ($errors as $field => [$message, $params]) {
                $notes[] = $field . ': ' . Craft::t('livehand-seo', $message, $params);
            }
            $add($area, $target, self::STATUS_SKIP, $notes);

            return;
        }
        $llms = Plugin::getInstance()->getLlms();
        $current = $llms->settings($site)->toArray();
        $status = $current === [] ? self::STATUS_ADD : ($settings->toArray() == $current ? self::STATUS_SAME : self::STATUS_CHANGE);
        $add($area, $target, $status, $notes);
        if ($apply && $status !== self::STATUS_SAME) {
            $llms->save($site, $settings);
        }
    }

    /** @param array<string, mixed> $lists */
    private function importCustomUrls(callable $add, bool $apply, Site $site, array $lists): void
    {
        $notes = [];
        $clean = ['urls' => [], 'sitemaps' => []];
        $baseUrl = (string)$site->getBaseUrl();
        foreach (array_keys($clean) as $key) {
            foreach (is_array($lists[$key] ?? null) ? $lists[$key] : [] as $entry) {
                if (!is_array($entry) || !is_string($entry['url'] ?? null)) {
                    continue;
                }
                $error = CustomUrls::errors([$entry], $baseUrl)[0] ?? null;
                if ($error !== null) {
                    $notes[] = $entry['url'] . ': ' . $error . ' ' . Craft::t('livehand-seo', 'Left out.');
                    continue;
                }
                $clean[$key][] = $entry;
            }
        }
        $sitemaps = Plugin::getInstance()->getSitemaps();
        $current = $sitemaps->custom($site->uid);
        $status = $current === ['urls' => [], 'sitemaps' => []] ? self::STATUS_ADD : ($clean == $current ? self::STATUS_SAME : self::STATUS_CHANGE);
        $add(Craft::t('livehand-seo', 'Sitemaps'), Craft::t('livehand-seo', 'Custom URLs: {name}', ['name' => $site->getName()]), $status, $notes);
        if ($apply && $status !== self::STATUS_SAME) {
            $sitemaps->saveCustom($site->uid, $clean['urls'], $clean['sitemaps']);
        }
    }

    /** @param array<string, mixed> $files */
    private function importSiteFiles(callable $add, bool $apply, Site $site, array $files): void
    {
        $siteFiles = Plugin::getInstance()->getSiteFiles();
        $area = Craft::t('livehand-seo', 'Site files');
        foreach ($files as $name => $content) {
            $file = SiteFile::tryFrom((string)$name);
            if ($file === null) {
                continue;
            }
            $target = $file->label() . ': ' . $site->getName();
            if (!$siteFiles->available()) {
                $add($area, $target, self::STATUS_SKIP, [Craft::t('livehand-seo', 'Not in this edition.')]);
                continue;
            }
            if (!$siteFiles->isAtHostRoot($site)) {
                $add($area, $target, self::STATUS_SKIP, [Craft::t('livehand-seo', 'The site isn’t at the root of its domain, where these files must be.')]);
                continue;
            }
            if ($file === SiteFile::Security) {
                if (!is_array($content)) {
                    continue;
                }
                $security = SecurityTxt::fromInput($content);
                $errors = $security->errors(new \DateTimeImmutable(), is_string($content['expires'] ?? null) ? $content['expires'] : '');
                if ($errors !== []) {
                    $add($area, $target, self::STATUS_SKIP, [reset($errors)]);
                    continue;
                }
                $current = $siteFiles->security($site);
                $status = $current->isEmpty() ? self::STATUS_ADD : ($current->toArray() == $security->toArray() ? self::STATUS_SAME : self::STATUS_CHANGE);
                $add($area, $target, $status);
                if ($apply && $status !== self::STATUS_SAME) {
                    $siteFiles->saveSecurity($site, $security);
                }
                continue;
            }
            if (!is_string($content)) {
                continue;
            }
            $current = $siteFiles->content($site, $file);
            // As save() stores it: one kind of line ending, a final newline.
            $normalized = trim(str_replace(["\r\n", "\r"], "\n", $content));
            $status = $current === '' ? self::STATUS_ADD : (trim($current) === $normalized ? self::STATUS_SAME : self::STATUS_CHANGE);
            $add($area, $target, $status);
            if ($apply && $status !== self::STATUS_SAME) {
                $siteFiles->save($site, $file, $content);
            }
        }
    }

    /**
     * Asset UIDs as volume handle and path, which carry over between projects.
     *
     * @param array<string, mixed> $values
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    private static function assetsToRefs(array $values, array $keys): array
    {
        foreach ($keys as $key) {
            if (!is_string($values[$key] ?? null) || $values[$key] === '') {
                continue;
            }
            $asset = Asset::find()->uid($values[$key])->status(null)->one();
            $volume = $asset?->getVolume();
            if ($asset === null || $volume === null) {
                unset($values[$key]);
                continue;
            }
            $values[$key] = ['volume' => $volume->handle, 'path' => $asset->getPath()];
        }

        return $values;
    }

    private static function refToAsset(mixed $ref): ?Asset
    {
        if (!is_array($ref) || !is_string($ref['volume'] ?? null) || !is_string($ref['path'] ?? null)) {
            return null;
        }
        $volume = Craft::$app->getVolumes()->getVolumeByHandle($ref['volume']);
        if ($volume === null) {
            return null;
        }
        foreach (Asset::find()->volumeId($volume->id)->filename(basename($ref['path']))->status(null)->all() as $asset) {
            if ($asset->getPath() === $ref['path']) {
                return $asset;
            }
        }

        return null;
    }

    private static function refLabel(mixed $ref): string
    {
        return is_array($ref) ? ((string)($ref['volume'] ?? '?') . '/' . (string)($ref['path'] ?? '?')) : '?';
    }

    /**
     * @param array<string, mixed> $data LlmsSettings::toArray()
     * @param callable(string): ?string $translate a group key in, the other project's key out (null drops it)
     * @return array<string, mixed>
     */
    private static function translateLlmsKeys(array $data, callable $translate): array
    {
        if (!is_array($data['sections'] ?? null)) {
            return $data;
        }
        $sections = [];
        foreach ($data['sections'] as $section) {
            if (!is_array($section) || !is_string($section['key'] ?? null)) {
                continue;
            }
            $key = $translate($section['key']);
            if ($key !== null) {
                $sections[] = ['key' => $key] + $section;
            }
        }
        $data['sections'] = $sections;

        return $data;
    }

    /** "section:{uid}" as "section:{handle}"; keys that aren't by UID stay as they are. */
    private static function groupKeyToHandle(string $key): ?string
    {
        [$kind, $id] = explode(':', $key, 2) + [1 => ''];
        $handle = match ($kind) {
            'section' => Craft::$app->getEntries()->getSectionByUid($id)?->handle,
            'categoryGroup' => Craft::$app->getCategories()->getGroupByUid($id)?->handle,
            Llms::SINGLES_KEY, 'elementType' => $id,
            default => PageSources::byKind($kind)?->groupByUid($id)?->handle ?? (PageSources::byKind($kind) === null ? $id : null),
        };

        return $handle === null ? null : ($id === '' ? $kind : $kind . ':' . $handle);
    }

    private static function groupKeyToUid(string $key): ?string
    {
        [$kind, $handle] = explode(':', $key, 2) + [1 => ''];
        $uid = match ($kind) {
            'section' => Craft::$app->getEntries()->getSectionByHandle($handle)?->uid,
            'categoryGroup' => Craft::$app->getCategories()->getGroupByHandle($handle)?->uid,
            Llms::SINGLES_KEY, 'elementType' => $handle,
            default => PageSources::byKind($kind)?->groupByHandle($handle)?->uid,
        };

        return $uid === null ? null : ($handle === '' ? $kind : $kind . ':' . $uid);
    }

    private static function siteByUid(string $uid): ?Site
    {
        return Sites::byUid($uid);
    }

    /**
     * x-default choices for the file: site group name → site handle or "none".
     *
     * @param array<array-key, mixed> $byUid
     * @return array<string, string>
     */
    private static function xDefaultsByName(array $byUid): array
    {
        $out = [];
        $sites = Craft::$app->getSites();
        foreach ($byUid as $groupUid => $siteUid) {
            $group = is_string($groupUid) ? $sites->getGroupByUid($groupUid) : null;
            $site = is_string($siteUid) && $siteUid !== XDefault::NONE ? Sites::byUid($siteUid) : null;
            if ($group !== null && ($siteUid === XDefault::NONE || $site !== null)) {
                $out[(string)$group->getName()] = $site?->handle ?? XDefault::NONE;
            }
        }

        return $out;
    }

    /**
     * x-default choices from a file, back to this project's UIDs. A group
     * whose site isn't here keeps its current choice; a group the file
     * leaves out uses its primary site, as when it was exported.
     *
     * @param array<array-key, mixed> $byName
     * @param array<string, string> $current
     * @return array{0: array<string, string>, 1: list<string>} the choices, and the group names that didn't match
     */
    private static function xDefaultsByUid(array $byName, array $current): array
    {
        $sites = Craft::$app->getSites();
        $groups = [];
        foreach ($sites->getAllGroups() as $group) {
            $groups[(string)$group->getName()] = $group;
        }
        $out = [];
        $skipped = [];
        foreach ($byName as $name => $handle) {
            $group = $groups[(string)$name] ?? null;
            $site = is_string($handle) && $handle !== XDefault::NONE ? $sites->getSiteByHandle($handle, true) : null;
            if ($group === null || ($handle !== XDefault::NONE && ($site === null || (int)$site->groupId !== (int)$group->id))) {
                $skipped[] = (string)$name;
                if ($group !== null && isset($current[(string)$group->uid])) {
                    $out[(string)$group->uid] = $current[(string)$group->uid];
                }
                continue;
            }
            $out[(string)$group->uid] = $site?->uid ?? XDefault::NONE;
        }

        return [$out, $skipped];
    }
}
