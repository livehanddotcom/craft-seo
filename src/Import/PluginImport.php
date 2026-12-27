<?php

declare(strict_types=1);

namespace LiveHand\Seo\Import;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\MissingField;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Section\Sections;
use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\DB;
use LiveHand\Seo\Cp\Identity;
use LiveHand\Seo\Cp\NewsSitemap;
use LiveHand\Seo\Cp\SiteFiles;
use LiveHand\Seo\Cp\Sitemaps;
use LiveHand\Seo\Cp\Text;
use LiveHand\Seo\Engine\Import\Seomatic\DefaultsImport;
use LiveHand\Seo\Engine\Import\Seomatic\Fidelity;
use LiveHand\Seo\Engine\Import\Seomatic\Note;
use LiveHand\Seo\Engine\SiteFiles\SecurityTxt;
use LiveHand\Seo\Engine\SiteFiles\SiteFile;
use LiveHand\Seo\Engine\Sitemap\CustomUrls;
use LiveHand\Seo\Engine\Subject\Overrides;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Field\SeoField;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\Defaults;
use LiveHand\Seo\Publishing\FieldPath;

/**
 * What the imports from other SEO plugins share: saving imported defaults,
 * adding the LiveHand SEO field next to the other plugin's field, reading
 * that field's stored values (also once the plugin is uninstalled), and
 * filling only what's blank in LiveHand SEO fields.
 */
abstract class PluginImport
{
    /** Handle for the LiveHand SEO field an import adds when there's none. */
    public const NEW_FIELD_HANDLE = 'livehandSeo';

    /** The other plugin's name, for notes. */
    public const SOURCE_NAME = '';

    /** Pages whose notes the preview works out; the import itself has no limit. */
    public const PREVIEW_PAGES = 2000;

    /** security.txt's optional fields, as the file names them, for notes. */
    private const SECURITY_FIELDS = [
        'encryption' => 'Encryption',
        'policy' => 'Policy',
        'acknowledgments' => 'Acknowledgments',
        'hiring' => 'Hiring',
        'preferredLanguages' => 'Preferred-Languages',
    ];

    /** Whether a field is the other plugin's SEO field (or what's left of it, uninstalled). */
    abstract public static function isSourceField(FieldInterface $field): bool;

    /** Resume from a completed batch, ordered by the immutable site row ID. */
    public function __construct(private int $after = 0, private ?\Closure $checkpoint = null, private ?\Closure $heartbeat = null) {}

    private function candidates()
    {
        return DB::table('elements_sites as es')->join('entries as e','e.id','=','es.elementId')
            ->join('elements as el','el.id','=','es.elementId')
            ->whereNull('el.dateDeleted')->whereNull('el.draftId')->whereNull('el.revisionId')
            ->where('es.id','>',$this->after);
    }

    protected function total(): int
    {
        return $this->candidates()->count();
    }

    /** @return \Generator<int, Entry> */
    protected function pages(): \Generator
    {
        $cursor = $this->after;
        while (true) {
            $rows = $this->candidates()->where('es.id', '>', $cursor)->orderBy('es.id')->limit(50)
                ->get(['es.id','es.elementId','es.siteId']);
            if ($rows->isEmpty()) {
                return;
            }
            foreach ($rows->groupBy('siteId') as $siteId => $group) {
                $entries = Entry::find()->siteId((int)$siteId)->status(null)->id($group->pluck('elementId')->all())->all();
                foreach ($entries as $entry) {
                    if ($this->heartbeat) {
                        ($this->heartbeat)();
                    }
                    yield $entry;
                }
            }
            $cursor = (int)$rows->last()->id;
            if ($this->checkpoint) {
                ($this->checkpoint)($cursor);
            }
        }
    }

    /**
     * Saves the defaults, identities and separator. Values that fail
     * validation are left out and added to the returned notes.
     *
     * @return list<Note>
     */
    public function applyDefaults(DefaultsImport $import): array
    {
        $plugin = Plugin::getInstance();
        $defaults = app(Defaults::class);
        $notes = [];

        foreach ($import->sites as $siteUid => $values) {
            $values = $this->valid($values, 'Site defaults', $notes);
            $defaults->saveSiteDefaults($siteUid, array_merge($defaults->getSiteDefaults($siteUid), $values));
        }
        foreach ($import->entryTypes as $entryTypeUid => $values) {
            $layout = app(EntryTypes::class)->getEntryTypeByUid($entryTypeUid)?->getFieldLayout();
            $values = $this->valid($values, 'Entry type defaults', $notes, $layout);
            $defaults->saveEntryTypeDefaults($entryTypeUid, array_merge($defaults->getEntryTypeDefaults($entryTypeUid), $values));
        }
        $identity = app(Identity::class);
        foreach ($import->identities as $groupUid => $config) {
            $group = app(\CraftCms\Cms\Site\SiteGroups::class)->getGroupByUid($groupUid);
            if ($group === null) {
                continue;
            }
            // Identity::clean() takes what the identity screen posts.
            $posted = $config;
            $posted['sameAs'] = implode("\n", is_array($config['sameAs'] ?? null) ? $config['sameAs'] : []);
            [$clean, $errors] = $identity::clean($posted);
            foreach ($errors as $key => $message) {
                unset($clean[$key], $clean['address'][$key]);
                $notes[] = new Note(Fidelity::Unsupported, 'Identity', (string)$key, $message);
            }
            $identity->save($group, $clean);
        }

        // Custom sitemap URLs and other sitemaps: add to what's there, once each.
        $sitemaps = app(Sitemaps::class);
        foreach ($import->sitemaps as $siteUid => $lists) {
            $site = app(Sites::class)->getAllSites(true)->firstWhere('uid', $siteUid);
            if ($site === null) {
                continue;
            }
            $baseUrl = (string)$site->getBaseUrl();
            $current = $sitemaps->custom($siteUid);
            $merged = [];
            foreach (['urls' => 'Custom sitemap URLs', 'sitemaps' => 'Other sitemaps'] as $key => $setting) {
                $merged[$key] = $current[$key];
                $seen = array_column($current[$key], 'url');
                foreach ($lists[$key] as $entry) {
                    $error = CustomUrls::errors([$entry], $baseUrl)[0] ?? null;
                    if ($error !== null) {
                        $notes[] = new Note(Fidelity::Unsupported, $site->getName(), $setting, $error . ' Not imported.', $entry['url']);
                        continue;
                    }
                    if (!in_array($entry['url'], $seen, true)) {
                        $merged[$key][] = $entry;
                        $seen[] = $entry['url'];
                    }
                }
            }
            if ($merged !== $current) {
                $sitemaps->saveCustom($siteUid, $merged['urls'], $merged['sitemaps']);
            }
        }

        // News sections: added to the Google News sitemap's. Publication
        // names only for sites with none set here.
        $news = app(NewsSitemap::class);
        if ($import->newsSections !== [] && Feature::NewsSitemap->enabled()) {
            $current = $news->settings();
            $sections = $current['sections'];
            foreach ($import->newsSections as $sectionId) {
                $section = app(Sections::class)->getSectionById((int)$sectionId);
                if ($section !== null && !in_array($section->uid, $sections, true)) {
                    $sections[] = $section->uid;
                }
            }
            $names = $current['names'] + $import->newsPublicationNames;
            if ($sections !== $current['sections'] || $names !== $current['names']) {
                $news->save($sections, $names);
            }
        }

        // ads.txt, security.txt and humans.txt: only where the site has none yet.
        $siteFiles = app(SiteFiles::class);
        if (Feature::SiteFiles->enabled()) {
            foreach ($import->siteFiles as $siteUid => $files) {
                $site = app(Sites::class)->getAllSites(true)->firstWhere('uid', $siteUid);
                foreach ($files as $name => $text) {
                    $file = SiteFile::tryFrom($name);
                    if ($site === null || $file === null) {
                        continue;
                    }
                    if (!$siteFiles->isAtHostRoot($site)) {
                        $notes[] = new Note(Fidelity::Unsupported, $site->getName(), $file->label(), 'The site isn’t at the root of its domain, where these files must be. Not imported.');
                        continue;
                    }
                    if ($siteFiles->text($site, $file) !== null) {
                        $notes[] = new Note(Fidelity::Approximate, $site->getName(), $file->label(), 'Already set under ' . Plugin::getInstance()->productName() . ' → Site files: kept.');
                        continue;
                    }
                    if ($file !== SiteFile::Security) {
                        $siteFiles->save($site, $file, $text);
                        continue;
                    }
                    $fields = SecurityTxt::parse($text);
                    // SEOmatic's own was renewed automatically: a year from now.
                    $fields['expires'] ??= (new \DateTimeImmutable('+1 year'))->format('Y-m-d');
                    $security = SecurityTxt::fromInput($fields);
                    $errors = $security->errors(new \DateTimeImmutable(), $fields['expires']);
                    // An optional link it can't use (not https://, say) is left out, not the whole file.
                    $optional = array_diff_key($errors, ['contacts' => true, 'expires' => true]);
                    if ($optional !== []) {
                        foreach ($optional as $key => $error) {
                            $notes[] = new Note(Fidelity::Approximate, $site->getName(), $file->label(), (self::SECURITY_FIELDS[$key] ?? $key) . ': ' . $error . ' Left out.', (string)($fields[$key] ?? ''));
                            unset($fields[$key]);
                        }
                        $security = SecurityTxt::fromInput($fields);
                        $errors = $security->errors(new \DateTimeImmutable(), $fields['expires']);
                    }
                    if ($errors !== []) {
                        $notes[] = new Note(Fidelity::Unsupported, $site->getName(), $file->label(), reset($errors) . ' Not imported.');
                        continue;
                    }
                    $siteFiles->saveSecurity($site, $security);
                }
            }
        }

        $separator = $import->titleSeparator;
        if ($separator !== null && $separator !== Plugin::settings()->titleSeparator) {
            // Craft stores only the keys it's given, so merge into what's stored.
            $stored = app(ProjectConfig::class)->get('plugins.livehand-seo.settings');
            app(Plugins::class)->savePluginSettings($plugin, array_merge(is_array($stored) ? $stored : [], ['titleSeparator' => $separator]));
        }

        return $notes;
    }

    /**
     * Adds the LiveHand SEO field next to the other plugin's in every field layout
     * that has one, creating the field first when there's none.
     *
     * @return list<string> the layouts it was added to
     */
    public function addFields(): array
    {
        $added = [];
        $target = null;

        foreach (app(EntryTypes::class)->getAllEntryTypes() as $entryType) {
            if ($this->addFieldTo($entryType->getFieldLayout(), $target)) {
                if (!app(EntryTypes::class)->saveEntryType($entryType)) {
                    throw new \RuntimeException('Could not save the field layout for '.$entryType->name);
                }
                $added[] = $entryType->getUiLabel();
            }
        }

        return $added;
    }

    /** The LiveHand SEO field the import uses: the first one there is. */
    public function targetField(): ?SeoField
    {
        return SeoField::first(app(Fields::class)->getAllFields());
    }

    /**
     * The other plugin's fields and the layouts they're in.
     *
     * @return list<array{handle: string, name: string, layouts: list<string>}>
     */
    public function fieldUses(): array
    {
        $uses = [];
        $layouts = [];
        foreach (app(EntryTypes::class)->getAllEntryTypes() as $entryType) {
            $layouts[] = [$entryType->getUiLabel(), $entryType->getFieldLayout()];
        }
        foreach ($layouts as [$label, $layout]) {
            foreach ($layout->getCustomFields() as $field) {
                if (static::isSourceField($field)) {
                    $uses[$field->handle] ??= ['handle' => (string)$field->handle, 'name' => Text::field($field), 'layouts' => []];
                    $uses[$field->handle]['layouts'][] = (string)$label;
                }
            }
        }

        return array_values($uses);
    }

    /**
     * The other plugin's stored field value. With that plugin disabled its field is a
     * MissingField, which Craft loads no value for, so it's read from the
     * element's stored content instead (as it is for fields that serialize
     * to an object).
     */
    protected static function storedValue(ElementInterface $element, FieldInterface $field): mixed
    {
        if (!$field instanceof MissingField) {
            $value = $element->getSerializedFieldValues([(string)$field->handle])[$field->handle] ?? null;
            // Some fields serialize to an object, which the database stores
            // as JSON: read what's stored then (it keeps older formats too).
            if (!is_object($value)) {
                return $value;
            }
        }
        $uid = $field->layoutElement?->uid;
        if ($uid === null || $element->id === null) {
            return null;
        }
        $content = DB::table('elements_sites')
            ->where(['elementId' => $element->id, 'siteId' => $element->siteId])->value('content');
        $content = is_string($content) ? json_decode($content, true) : $content;

        return is_array($content) ? ($content[$uid] ?? null) : null;
    }

    /**
     * Fills what's blank in $base from $with; $base's own values win.
     */
    protected static function fill(Overrides $base, Overrides $with): Overrides
    {
        $values = $base->toArray();
        foreach ($with->toArray() as $key => $value) {
            if (($values[$key] ?? null) === null && $value !== null) {
                $values[$key] = $value;
            }
        }

        return Overrides::fromArray($values);
    }

    /**
     * Adds $target (created on first use) after the layout's field from the other plugin.
     */
    protected function addFieldTo(FieldLayout $layout, ?SeoField &$target): bool
    {
        $fields = $layout->getCustomFields();
        $theirs = array_find($fields, static::isSourceField(...));
        if ($theirs === null || FieldPath::seo($fields) !== null) {
            return false;
        }

        $target ??= $this->targetField() ?? $this->createField($theirs);
        foreach ($layout->getTabs() as $tab) {
            $elements = [];
            $placed = false;
            foreach ($tab->getElements() as $element) {
                $elements[] = $element;
                if (!$placed && $element instanceof CustomField && $element->getField()->id === $theirs->id) {
                    $elements[] = new CustomField($target);
                    $placed = true;
                }
            }
            if ($placed) {
                $tab->setElements($elements);

                return true;
            }
        }

        return false;
    }

    protected function createField(FieldInterface $like): SeoField
    {
        $fields = app(Fields::class);
        $handle = self::NEW_FIELD_HANDLE;
        for ($i = 2; $fields->getFieldByHandle($handle) !== null; $i++) {
            $handle = self::NEW_FIELD_HANDLE . $i;
        }
        $field = new SeoField([
            'name' => 'LiveHand SEO',
            'handle' => $handle,
            'translationMethod' => $like->translationMethod,
        ]);
        if (!$fields->saveField($field)) {
            throw new \RuntimeException('Couldn’t create the LiveHand SEO field: ' . implode(' ', $field->errors()->all()));
        }

        return $field;
    }

    /**
     * Keeps the values Defaults would accept, noting any it wouldn't.
     *
     * @param array<string, string|bool> $values
     * @param list<Note> $notes
     * @return array<string, string|bool>
     */
    protected function valid(array $values, string $where, array &$notes, ?FieldLayout $layout = null): array
    {
        // The importer gives the image as an asset ID; defaults store its UID.
        if (isset($values['ogImage'])) {
            $asset = ctype_digit((string)$values['ogImage']) ? \CraftCms\Cms\Asset\Elements\Asset::find()->site("*")->id((int)$values['ogImage'])->one() : null;
            if ($asset === null) {
                $notes[] = new Note(Fidelity::Unsupported, $where, 'Social image', 'The image ' . static::SOURCE_NAME . ' used no longer exists.', (string)$values['ogImage']);
                unset($values['ogImage']);
            } else {
                $values['ogImage'] = $asset->uid;
            }
        }
        $errors = app(Defaults::class)->validate($values, $layout);
        foreach ($errors as $key => $message) {
            $notes[] = new Note(Fidelity::Unsupported, $where, $key, $message, (string)$values[$key]);
            unset($values[$key]);
        }

        return $values;
    }

    /** @return array<string, mixed> */
    protected static function fieldSettings(FieldInterface $field): array
    {
        if ($field instanceof MissingField) {
            return is_array($field->settings) ? ProjectConfigHelper::unpackAssociativeArrays($field->settings) : [];
        }

        return $field->getSettings();
    }

    /**
     * Counts a page note for the report, with a few example pages.
     *
     * @param array<string, array{note: Note, count: int, examples: list<string>}> $notes
     */
    protected static function countNote(array &$notes, Note $note, string $where, ?string $key = null): void
    {
        $key ??= $note->fidelity->value . "\0" . $note->setting . "\0" . $note->message;
        $notes[$key] ??= ['note' => $note, 'count' => 0, 'examples' => []];
        $notes[$key]['count']++;
        if (count($notes[$key]['examples']) < 3) {
            $notes[$key]['examples'][] = $where;
        }
    }
}
