<?php

namespace livehand\seo\services;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\db\Query;
use craft\commerce\elements\Product;
use craft\elements\Category;
use craft\elements\Entry;
use craft\fields\MissingField;
use craft\fields\PlainText;
use craft\models\Site;
use livehand\seo\engine\Import\Seomatic\DefaultsImport;
use livehand\seo\engine\Import\Seomatic\FieldSettings;
use livehand\seo\engine\Import\Seomatic\Fidelity;
use livehand\seo\engine\Import\Seomatic\Note;
use livehand\seo\engine\Import\Seomatic\SeomaticBundle;
use livehand\seo\engine\Import\Seomatic\SeomaticCategoryGroup;
use livehand\seo\engine\Import\Seomatic\SeomaticProductType;
use livehand\seo\engine\Import\Seomatic\SeomaticEntryType;
use livehand\seo\engine\Import\Seomatic\SeomaticImporter;
use livehand\seo\engine\Import\Seomatic\SeomaticSite;
use livehand\seo\engine\Resolve\ResolveContext;
use livehand\seo\engine\Subject\Overrides;
use livehand\seo\engine\Template\SafeTokenEngine;
use livehand\seo\engine\Template\TemplateSyntaxError;
use livehand\seo\fields\SeoField;
use livehand\seo\helpers\Commerce;
use livehand\seo\helpers\SiteContexts;
use livehand\seo\subjects\ElementSubject;
use livehand\seo\helpers\Batches;

/**
 * Imports SEOmatic: its settings as SEO defaults, its site identity, its
 * separator, and each page's SEOmatic field values as SEO field values.
 *
 * Everything is read from SEOmatic's tables and field content, so it works
 * whether SEOmatic is still installed or not. The engine does the
 * translating (see SeomaticImporter); this service reads and saves.
 *
 * Field values only fill what's blank in the LiveHand SEO field, so
 * importing twice is safe and never overwrites what editors set since.
 */
class SeomaticImport extends PluginImport
{
    public const SOURCE_NAME = 'SEOmatic';

    /** SEOmatic's "SEO Settings" field type. */
    public const FIELD_CLASS = 'nystudio107\\seomatic\\fields\\SeoSettings';

    private const BUNDLES_TABLE = '{{%seomatic_metabundles}}';

    /** Whether SEOmatic's settings table exists and has settings in it. */
    public function hasData(): bool
    {
        return Craft::$app->getDb()->tableExists(self::BUNDLES_TABLE)
            && (new Query())->from(self::BUNDLES_TABLE)->exists();
    }

    /** Whether SEOmatic is installed and enabled (and so still outputs tags). */
    public function seomaticActive(): bool
    {
        return Craft::$app->getPlugins()->isPluginEnabled('seomatic');
    }

    public function importer(): SeomaticImporter
    {
        $sites = array_map(
            static fn (Site $site): SeomaticSite => new SeomaticSite((string)$site->id, $site->uid, $site->getGroup()->uid, $site->getName(), (bool)$site->primary, $site->getBaseUrl()),
            Craft::$app->getSites()->getAllSites(true),
        );

        $handles = static fn (array $fields): array => array_values(array_map(static fn (FieldInterface $f): string => (string)$f->handle, $fields));

        $entryTypes = [];
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            foreach ($section->getEntryTypes() as $entryType) {
                $layout = $entryType->getFieldLayout();
                $fields = $layout->getCustomFields();
                $entryTypes[] = new SeomaticEntryType(
                    (string)$entryType->id,
                    $entryType->uid,
                    $entryType->getUiLabel(),
                    (string)$section->id,
                    $section->name,
                    $handles($fields),
                    $handles(array_filter($fields, self::isTextField(...))),
                    array_keys(Defaults::imageFields($layout)),
                );
            }
        }

        $categoryGroups = [];
        foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
            $layout = $group->getFieldLayout();
            $fields = $layout->getCustomFields();
            $categoryGroups[] = new SeomaticCategoryGroup(
                (string)$group->id,
                $group->uid,
                $group->name,
                $handles($fields),
                $handles(array_filter($fields, self::isTextField(...))),
                array_keys(Defaults::imageFields($layout)),
            );
        }

        $productTypes = [];
        foreach (Commerce::productTypes() as $productType) {
            $layout = $productType->getFieldLayout();
            $fields = $layout->getCustomFields();
            $productTypes[] = new SeomaticProductType(
                (string)$productType->id,
                (string)$productType->uid,
                (string)$productType->name,
                $handles($fields),
                $handles(array_filter($fields, self::isTextField(...))),
                array_keys(Defaults::imageFields($layout)),
            );
        }

        $bundles = array_map(
            static fn (array $row): SeomaticBundle => SeomaticBundle::fromRow($row),
            Craft::$app->getDb()->tableExists(self::BUNDLES_TABLE) ? (new Query())->from(self::BUNDLES_TABLE)->all() : [],
        );

        return new SeomaticImporter($sites, $entryTypes, $bundles, $this->settings(), $categoryGroups, $productTypes);
    }

    /**
     * What the import would do, without saving anything.
     *
     * @return array{defaults: DefaultsImport, fields: list<array{handle: string, name: string, layouts: list<string>}>, target: SeoField|null, pages: array{checked: int, total: int, withValues: int, notes: list<array{note: Note, count: int, examples: list<string>}>}}
     */
    public function preview(): array
    {
        $importer = $this->importer();
        $pages = $this->fieldValues($importer, false, self::PREVIEW_PAGES);

        return [
            'defaults' => $importer->defaults(),
            'fields' => $this->fieldUses(),
            'target' => $this->targetField(),
            'pages' => $pages,
        ];
    }

    /**
     * Imports every page's SEOmatic field values into its LiveHand SEO field.
     *
     * @param callable(int, int): void|null $progress called with (done, total)
     * @return array{checked: int, total: int, withValues: int, saved: int, notes: list<array{note: Note, count: int, examples: list<string>}>}
     */
    public function importFieldValues(?callable $progress = null): array
    {
        return $this->fieldValues($this->importer(), true, null, $progress);
    }

    /** The import, start to finish (the console command and tests use it). */
    public function run(?callable $progress = null): array
    {
        $importer = $this->importer();
        $import = $importer->defaults();
        $notes = $this->applyDefaults($import);
        $layouts = $this->addFields();
        $pages = $this->importFieldValues($progress);

        return ['defaults' => $import, 'notes' => $notes, 'layouts' => $layouts, 'pages' => $pages];
    }

    // -----------------------------------------------------------------------

    /**
     * Works out (and with $save, saves) the LiveHand SEO field values of
     * every page that has SEOmatic field values.
     *
     * @return array{checked: int, total: int, withValues: int, saved: int, notes: list<array{note: Note, count: int, examples: list<string>}>}
     */
    private function fieldValues(SeomaticImporter $importer, bool $save, ?int $limit = null, ?callable $progress = null): array
    {
        $engine = new SafeTokenEngine();
        $elements = Craft::$app->getElements();
        $fieldSettings = [];
        $result = ['checked' => 0, 'total' => 0, 'withValues' => 0, 'saved' => 0, 'notes' => []];
        $notes = [];

        $queries = [];
        foreach (self::elementTypes() as $elementType) {
            $queries[] = $elementType::find()->site('*')->unique(false)->status(null)->drafts(false)->revisions(false)->provisionalDrafts(false);
        }
        // Only for the progress bar: counting every row of every site is slow
        // on a big site, and the preview (a page load) has no use for it.
        if ($progress !== null) {
            foreach ($queries as $query) {
                $result['total'] += (int)$query->count();
            }
        }

        $done = 0;
        foreach ($queries as $query) {
            foreach (Batches::elements($query) as $element) {
                /** @var ElementInterface $element */
                $done++;
                if ($progress !== null && $done % 50 === 0) {
                    $progress($done, $result['total']);
                }
                if ($limit !== null && $result['checked'] >= $limit) {
                    break 2;
                }
                $layout = $element->getFieldLayout();
                $seomaticFields = array_filter($layout?->getCustomFields() ?? [], self::isSeomaticField(...));
                if ($seomaticFields === []) {
                    continue;
                }
                $result['checked']++;

                $target = null;
                foreach ($layout->getCustomFields() as $field) {
                    if ($field instanceof SeoField) {
                        $target = $field;
                        break;
                    }
                }

                $site = $element->getSite();
                $where = trim(($element->title ?? '') . ' (' . $site->getName() . ')');
                $context = new ResolveContext(new ElementSubject($element), SiteContexts::fromSite($site));
                $render = static function (string $template) use ($engine, $context): string {
                    try {
                        return $engine->compile($template)->render($context);
                    } catch (TemplateSyntaxError) {
                        return '';
                    }
                };
                $page = $importer->page(
                    (string)$site->id,
                    $element instanceof Entry ? (string)$element->typeId : null,
                    $element instanceof Category ? (string)$element->groupId : null,
                    $element instanceof Product ? (string)$element->typeId : null,
                );

                $imported = new Overrides();
                foreach ($seomaticFields as $field) {
                    $value = self::storedValue($element, $field);
                    if ($value === null || $value === '' || $value === []) {
                        continue;
                    }
                    $fieldSettings[$field->handle] ??= FieldSettings::fromSettings(self::fieldSettings($field));
                    $import = $importer->fieldValue($value, $fieldSettings[$field->handle], $page, $render, $where, $element->getUrl());
                    $imported = self::fill($imported, $import->overrides);
                    foreach ($import->notes as $note) {
                        $key = $note->fidelity->value . "\0" . $note->setting . "\0" . $note->message;
                        $notes[$key] ??= ['note' => $note, 'count' => 0, 'examples' => []];
                        $notes[$key]['count']++;
                        if (count($notes[$key]['examples']) < 3) {
                            $notes[$key]['examples'][] = $where;
                        }
                    }
                }
                if ($imported->isEmpty()) {
                    continue;
                }
                $result['withValues']++;

                // (A preview doesn't count this: the import adds the field first.)
                if ($target === null && $save) {
                    $key = 'no-field';
                    $notes[$key] ??= ['note' => new Note(Fidelity::Unsupported, '', 'SEO field', 'The page’s field layout has no LiveHand SEO field, so its values weren’t imported.'), 'count' => 0, 'examples' => []];
                    $notes[$key]['count']++;
                    if (count($notes[$key]['examples']) < 3) {
                        $notes[$key]['examples'][] = $where;
                    }
                    continue;
                }
                if (!$save || $target === null) {
                    continue;
                }

                $current = $element->getFieldValue((string)$target->handle);
                $merged = self::fill($current instanceof Overrides ? $current : new Overrides(), $imported);
                if ($current instanceof Overrides && $merged->toArray() === $current->toArray()) {
                    continue;
                }
                $element->setFieldValue((string)$target->handle, $merged);
                $element->resaving = true;
                if ($elements->saveElement($element, false, false, false)) {
                    $result['saved']++;
                }
            }
        }

        $result['notes'] = array_values($notes);

        return $result;
    }

    /**
     * SEOmatic's settings: from the plugin when it's installed (so config
     * file overrides count), else as last stored in project config.
     *
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        $plugin = Craft::$app->getPlugins()->getPlugin('seomatic');
        if ($plugin !== null && $plugin->getSettings() !== null) {
            return $plugin->getSettings()->toArray();
        }
        $stored = Craft::$app->getProjectConfig()->get('plugins.seomatic.settings');

        return is_array($stored) ? $stored : [];
    }

    public static function isSourceField(FieldInterface $field): bool
    {
        return self::isSeomaticField($field);
    }

    public static function isSeomaticField(FieldInterface $field): bool
    {
        return $field::class === self::FIELD_CLASS
            || ($field instanceof MissingField && $field->expectedType === self::FIELD_CLASS);
    }

    /** Fields whose values token templates read as text. */
    private static function isTextField(FieldInterface $field): bool
    {
        return $field instanceof PlainText
            || in_array($field::class, ['craft\\redactor\\Field', 'craft\\ckeditor\\Field'], true);
    }
}
