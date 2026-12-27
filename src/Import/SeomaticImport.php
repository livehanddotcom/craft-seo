<?php

declare(strict_types=1);

namespace LiveHand\Seo\Import;

use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\MissingField;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Section\Sections;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LiveHand\Seo\Engine\Import\Seomatic\DefaultsImport;
use LiveHand\Seo\Engine\Import\Seomatic\Fidelity;
use LiveHand\Seo\Engine\Import\Seomatic\FieldSettings;
use LiveHand\Seo\Engine\Import\Seomatic\Note;
use LiveHand\Seo\Engine\Import\Seomatic\SeomaticBundle;
use LiveHand\Seo\Engine\Import\Seomatic\SeomaticCategoryGroup;
use LiveHand\Seo\Engine\Import\Seomatic\SeomaticEntryType;
use LiveHand\Seo\Engine\Import\Seomatic\SeomaticImporter;
use LiveHand\Seo\Engine\Import\Seomatic\SeomaticSite;
use LiveHand\Seo\Engine\Resolve\ResolveContext;
use LiveHand\Seo\Engine\Subject\Overrides;
use LiveHand\Seo\Engine\Template\SafeTokenEngine;
use LiveHand\Seo\Engine\Template\TemplateSyntaxError;
use LiveHand\Seo\Field\SeoField;
use LiveHand\Seo\Publishing\Defaults;
use LiveHand\Seo\Publishing\Documents;
use LiveHand\Seo\Publishing\FieldPath;
use LiveHand\Seo\Publishing\Page;
use LiveHand\Seo\Publishing\Visitor;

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

    private const BUNDLES_TABLE = 'seomatic_metabundles';

    /** Whether SEOmatic's settings table exists and has settings in it. */
    public function hasData(): bool
    {
        return Schema::hasTable(self::BUNDLES_TABLE)
            && DB::table(self::BUNDLES_TABLE)->exists();
    }

    public function defaults(): DefaultsImport
    {
        return $this->convertedDefaults($this->importer());
    }

    /** Whether SEOmatic is installed and enabled (and so still outputs tags). */
    public function seomaticActive(): bool
    {
        return app(Plugins::class)->isPluginEnabled('seomatic');
    }

    /** Original group IDs by converted entry type ID. */
    private array $groups = [];
    private array $unmapped = [];

    public function importer(): SeomaticImporter
    {
        $sites = array_map(
            static fn (Site $site): SeomaticSite => new SeomaticSite((string)$site->id, $site->uid, $site->getGroup()->uid, $site->getName(), (bool)$site->primary, $site->getBaseUrl()),
            app(Sites::class)->getAllSites(true)->all(),
        );

        $handles = static fn (array $fields): array => array_values(array_map(static fn (FieldInterface $f): string => (string)$f->handle, $fields));

        $entryTypes = [];
        foreach (app(Sections::class)->getAllSections() as $section) {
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

        $bundles = array_map(
            static fn (array $row): SeomaticBundle => SeomaticBundle::fromRow($row),
            Schema::hasTable(self::BUNDLES_TABLE) ? DB::table(self::BUNDLES_TABLE)->get()->map(static fn ($row) => (array)$row)->all() : [],
        );

        // Entrify creates a section with the former group handle. Only
        // attach a retained category bundle to an unambiguous entry type.
        $this->groups = $this->unmapped = $groups = [];
        foreach ($bundles as $bundle) {
            if ($bundle->type !== SeomaticBundle::TYPE_CATEGORY_GROUP) {
                continue;
            }
            $section = app(Sections::class)->getSectionByHandle($bundle->handle);
            $types = $section?->getEntryTypes() ?? [];
            if (count($types) !== 1) {
                $this->unmapped[$bundle->handle] = new Note(Fidelity::Unsupported, $bundle->name, 'Category group', 'No unique converted entry type was found.');
                continue;
            }
            $type = reset($types);
            $layout = $type->getFieldLayout();
            $fields = $layout->getCustomFields();
            $this->groups[$type->id] = $bundle->sourceId;
            $groups[$type->uid] = new SeomaticCategoryGroup(
                $bundle->sourceId, $type->uid, $bundle->name, $handles($fields),
                $handles(array_filter($fields, self::isTextField(...))), array_keys(Defaults::imageFields($layout)),
            );
        }

        return new SeomaticImporter($sites, $entryTypes, $bundles, $this->settings(), array_values($groups));
    }

    private function convertedDefaults(SeomaticImporter $importer): DefaultsImport
    {
        $defaults = $importer->defaults();
        return new DefaultsImport(...array_replace(get_object_vars($defaults), [
            'entryTypes' => $defaults->entryTypes + $defaults->categoryGroups,
            'categoryGroups' => [],
            'notes' => [...$defaults->notes, ...array_values($this->unmapped)],
        ]));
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
            'defaults' => $this->convertedDefaults($importer),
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
        $import = $this->convertedDefaults($importer);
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
        $elements = app(\CraftCms\Cms\Element\Elements::class);
        $fieldSettings = [];
        $result = ['checked' => 0, 'total' => 0, 'withValues' => 0, 'saved' => 0, 'notes' => []];
        $notes = [];

        $result['total'] = $progress ? $this->total() : 0;
        $done = 0;
        foreach ($this->pages() as $element) {
            $done++;
            if ($progress !== null && $done % 50 === 0) {
                $progress($done, $result['total']);
            }
            if ($limit !== null && $result['checked'] >= $limit) {
                break;
            }
            $layout = $element->getFieldLayout();
            $seomaticFields = array_filter($layout?->getCustomFields() ?? [], self::isSeomaticField(...));
            if ($seomaticFields === []) {
                continue;
            }
            $result['checked']++;

            $target = FieldPath::seo($layout->getCustomFields());

            $site = $element->getSite();
            $where = trim(($element->title ?? '') . ' (' . $site->getName() . ')');
            $context = new ResolveContext(new Page($element), (new Documents())->context($site));
            $render = static function (string $template) use ($engine, $context, $site): string {
                try {
                    return Visitor::of($site, static fn () => $engine->compile($template)->render($context));
                } catch (TemplateSyntaxError) {
                    return '';
                }
            };
            $page = $importer->page(
                (string)$site->id,
                isset($this->groups[$element->typeId]) ? null : (string)$element->typeId,
                $this->groups[$element->typeId] ?? null,
                null,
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
            if (!$save) {
                continue;
            }

            $current = FieldPath::overrides($element);
            $merged = self::fill($current instanceof Overrides ? $current : new Overrides(), $imported);
            if ($current instanceof Overrides && $merged->toArray() === $current->toArray()) {
                continue;
            }
            FieldPath::set($element, $target, $merged);
            $element->resaving = true;
            if (!$elements->saveElement($element, false, false, false)) {
                self::countNote($notes, new Note(Fidelity::Unsupported, '', 'SEO field', 'The page couldn’t be saved. Its SEO values were skipped.'), $where, 'save-cancelled');
                continue;
            }
            $result['saved']++;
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
        $plugin = app(Plugins::class)->getPlugin('seomatic');
        if ($plugin !== null && $plugin->getSettings() !== null) {
            $settings = $plugin->getSettings();
            if ($settings instanceof \Illuminate\Contracts\Support\Arrayable) {
                return $settings->toArray();
            }
        }
        $stored = app(ProjectConfig::class)->get('plugins.seomatic.settings');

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
            || in_array($field::class, ['craft\\redactor\\Field', 'CraftCms\\Ckeditor\\Field'], true);
    }
}
