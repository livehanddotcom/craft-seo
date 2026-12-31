<?php

namespace livehand\seo\services;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\commerce\Plugin as CommercePlugin;
use craft\commerce\elements\Product;
use craft\db\Query;
use craft\elements\Category;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\MissingField;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\models\FieldLayout;
use livehand\seo\engine\Import\Seomatic\DefaultsImport;
use livehand\seo\engine\Import\Seomatic\Fidelity;
use livehand\seo\engine\Import\Seomatic\Note;
use livehand\seo\engine\Sitemap\CustomUrls;
use livehand\seo\engine\SiteFiles\SecurityTxt;
use livehand\seo\engine\SiteFiles\SiteFile;
use livehand\seo\engine\Subject\Overrides;
use livehand\seo\fields\SeoField;
use livehand\seo\helpers\Assets;
use livehand\seo\helpers\Commerce;
use livehand\seo\helpers\FieldPath;
use livehand\seo\helpers\Names;
use livehand\seo\helpers\Sites;
use livehand\seo\Plugin;
use yii\base\Component;

/**
 * What the imports from other SEO plugins share: saving imported defaults,
 * adding the LiveHand SEO field next to the other plugin's field, reading
 * that field's stored values (also once the plugin is uninstalled), and
 * filling only what's blank in LiveHand SEO fields.
 */
abstract class PluginImport extends Component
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

    /**
     * Element types that can have the other plugin's field and a LiveHand SEO field.
     *
     * @return list<class-string<\craft\base\ElementInterface>>
     */
    protected static function elementTypes(): array
    {
        return Commerce::isActive() ? [Entry::class, Category::class, Product::class] : [Entry::class, Category::class];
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
        $defaults = $plugin->getDefaults();
        $notes = [];

        foreach ($import->sites as $siteUid => $values) {
            $values = $this->valid($values, 'Site defaults', $notes);
            $defaults->saveSiteDefaults($siteUid, array_merge($defaults->getSiteDefaults($siteUid), $values));
        }
        foreach ($import->entryTypes as $entryTypeUid => $values) {
            $layout = Craft::$app->getEntries()->getEntryTypeByUid($entryTypeUid)?->getFieldLayout();
            $values = $this->valid($values, 'Entry type defaults', $notes, $layout);
            $defaults->saveEntryTypeDefaults($entryTypeUid, array_merge($defaults->getEntryTypeDefaults($entryTypeUid), $values));
        }
        foreach ($import->categoryGroups as $groupUid => $values) {
            $layout = Craft::$app->getCategories()->getGroupByUid($groupUid)?->getFieldLayout();
            $values = $this->valid($values, 'Category group defaults', $notes, $layout);
            $defaults->saveCategoryGroupDefaults($groupUid, array_merge($defaults->getCategoryGroupDefaults($groupUid), $values));
        }
        foreach ($import->productTypes as $productTypeUid => $values) {
            $productType = Commerce::productTypeByUid($productTypeUid);
            if ($productType === null) {
                continue;
            }
            $values = $this->valid($values, 'Product type defaults', $notes, $productType->getFieldLayout());
            $defaults->saveProductTypeDefaults($productTypeUid, array_merge($defaults->getProductTypeDefaults($productTypeUid), $values));
        }

        $identity = $plugin->getIdentity();
        foreach ($import->identities as $groupUid => $config) {
            $group = Craft::$app->getSites()->getGroupByUid($groupUid);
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
        $sitemaps = $plugin->getSitemaps();
        foreach ($import->sitemaps as $siteUid => $lists) {
            $site = Sites::byUid($siteUid);
            if ($site === null) {
                continue;
            }
            $baseUrl = (string)$site->getBaseUrl();
            $current = $sitemaps->custom($siteUid);
            $merged = [];
            foreach (['urls' => 'Custom sitemap URLs', 'sitemaps' => 'Other sitemaps'] as $key => $setting) {
                $merged[$key] = $current[$key];
                $seen = array_column($current[$key], 'url');
                foreach ($lists[$key] ?? [] as $entry) {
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
        $news = $plugin->getNewsSitemap();
        if ($import->newsSections !== [] && $news->available()) {
            $current = $news->settings();
            $sections = $current['sections'];
            foreach ($import->newsSections as $sectionId) {
                $section = Craft::$app->getEntries()->getSectionById((int)$sectionId);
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
        $siteFiles = $plugin->getSiteFiles();
        if ($siteFiles->available()) {
            foreach ($import->siteFiles as $siteUid => $files) {
                $site = Sites::byUid($siteUid);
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

        if ($import->titleSeparator !== null) {
            $plugin->changeSettings(['titleSeparator' => $import->titleSeparator]);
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

        foreach (Craft::$app->getEntries()->getAllEntryTypes() as $entryType) {
            if ($this->addFieldTo($entryType->getFieldLayout(), $target)) {
                Craft::$app->getEntries()->saveEntryType($entryType);
                $added[] = $entryType->getUiLabel();
            }
        }
        // Until the next request, Craft leaves sections that call an entry type by another name with its old layout (craftcms/cms#22403).
        foreach ($added === [] ? [] : Craft::$app->getEntries()->getAllSections() as $section) {
            foreach ($section->getEntryTypes() as $entryType) {
                $layout = $entryType->fieldLayoutId ? Craft::$app->getFields()->getLayoutById($entryType->fieldLayoutId) : null;
                if ($layout !== null) {
                    $entryType->setFieldLayout($layout);
                }
            }
        }
        foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
            if ($this->addFieldTo($group->getFieldLayout(), $target)) {
                Craft::$app->getCategories()->saveGroup($group);
                $added[] = $group->name;
            }
        }
        foreach (Commerce::productTypes() as $productType) {
            if ($this->addFieldTo($productType->getFieldLayout(), $target)) {
                CommercePlugin::getInstance()->getProductTypes()->saveProductType($productType);
                $added[] = (string)$productType->name;
            }
        }

        return $added;
    }


    /** The LiveHand SEO field the import uses: the first one there is. */
    public function targetField(): ?SeoField
    {
        foreach (Craft::$app->getFields()->getAllFields() as $field) {
            if ($field instanceof SeoField) {
                return $field;
            }
        }

        return null;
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
        foreach (Craft::$app->getEntries()->getAllEntryTypes() as $entryType) {
            $layouts[] = [$entryType->getUiLabel(), $entryType->getFieldLayout()];
        }
        foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
            $layouts[] = [$group->name, $group->getFieldLayout()];
        }
        foreach (Commerce::productTypes() as $productType) {
            $layouts[] = [$productType->name, $productType->getFieldLayout()];
        }
        foreach ($layouts as [$label, $layout]) {
            foreach ($layout->getCustomFields() as $field) {
                if (static::isSourceField($field)) {
                    $uses[$field->handle] ??= ['handle' => (string)$field->handle, 'name' => Names::field($field), 'layouts' => []];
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
        $content = (new Query())
            ->select('content')
            ->from('{{%elements_sites}}')
            ->where(['elementId' => $element->id, 'siteId' => $element->siteId])
            ->scalar();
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
        $theirs = null;
        foreach ($fields as $field) {
            if (static::isSourceField($field)) {
                $theirs = $field;
                break;
            }
        }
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
        $fields = Craft::$app->getFields();
        $handle = self::NEW_FIELD_HANDLE;
        for ($i = 2; $fields->getFieldByHandle($handle) !== null; $i++) {
            $handle = self::NEW_FIELD_HANDLE . $i;
        }
        /** @var SeoField $field */
        $field = $fields->createField([
            'type' => SeoField::class,
            'name' => 'LiveHand SEO',
            'handle' => $handle,
            'translationMethod' => $like->translationMethod ?? \craft\base\Field::TRANSLATION_METHOD_SITE,
        ]);
        if (!$fields->saveField($field)) {
            throw new \RuntimeException('Couldn’t create the LiveHand SEO field: ' . implode(' ', $field->getFirstErrors()));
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
            $asset = ctype_digit((string)$values['ogImage']) ? Assets::find((int)$values['ogImage']) : null;
            if ($asset === null) {
                $notes[] = new Note(Fidelity::Unsupported, $where, 'Social image', 'The image ' . static::SOURCE_NAME . ' used no longer exists.', (string)$values['ogImage']);
                unset($values['ogImage']);
            } else {
                $values['ogImage'] = $asset->uid;
            }
        }
        $errors = Plugin::getInstance()->getDefaults()->validate($values, $layout);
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
