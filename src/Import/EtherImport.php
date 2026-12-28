<?php

declare(strict_types=1);

namespace LiveHand\Seo\Import;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\MissingField;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Section\Sections;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\View\TemplateManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LiveHand\Seo\Engine\Import\Ether\EtherField;
use LiveHand\Seo\Engine\Import\Ether\EtherImporter;
use LiveHand\Seo\Engine\Import\Ether\EtherSettings;
use LiveHand\Seo\Engine\Import\Ether\EtherSite;
use LiveHand\Seo\Engine\Import\Ether\EtherSource;
use LiveHand\Seo\Engine\Import\Ether\TitleSegments;
use LiveHand\Seo\Engine\Import\Seomatic\DefaultsImport;
use LiveHand\Seo\Engine\Import\Seomatic\Fidelity;
use LiveHand\Seo\Engine\Import\Seomatic\Note;
use LiveHand\Seo\Engine\Resolve\ResolveContext;
use LiveHand\Seo\Engine\Subject\Overrides;
use LiveHand\Seo\Engine\Template\SafeTokenEngine;
use LiveHand\Seo\Engine\Template\TemplateSyntaxError;
use LiveHand\Seo\Field\SeoField;
use LiveHand\Seo\Publishing\Documents;
use LiveHand\Seo\Publishing\FieldPath;
use LiveHand\Seo\Publishing\Page;
use LiveHand\Seo\Publishing\Visitor;
use Throwable;

/**
 * Imports SEO by Ether: its settings as SEO defaults, its sitemap choices,
 * and each page's SEO by Ether field values as SEO field values. (Its
 * redirects are imported on the Redirects screen: see RedirectImports.)
 *
 * Settings, field settings and field content are read from project config
 * and the database, so it works whether SEO by Ether is still installed or
 * not. The engine does the translating (see EtherImporter); this service
 * reads, renders SEO by Ether's templates for each page the way it did, and
 * saves.
 *
 * Field values only fill what's blank in the LiveHand SEO field, so
 * importing twice is safe and never overwrites what editors set since.
 */
class EtherImport extends PluginImport
{
    public const SOURCE_NAME = 'SEO by Ether';

    /** SEO by Ether's field type. */
    public const FIELD_CLASS = 'ether\\seo\\fields\\SeoField';

    private const SITEMAP_TABLE = 'seo_sitemap';

    /** Whether there's anything of SEO by Ether's to import: its fields, or its settings. */
    public function hasData(): bool
    {
        foreach (app(Fields::class)->getAllFields() as $field) {
            if (self::isSourceField($field)) {
                return true;
            }
        }

        return $this->etherActive();
    }

    public function defaults(): DefaultsImport
    {
        return $this->importer()->defaults();
    }

    /** Whether SEO by Ether is installed and enabled (and so still outputs tags). */
    public function etherActive(): bool
    {
        return app(Plugins::class)->isPluginEnabled('seo') && class_exists('ether\\seo\\Seo');
    }

    public function importer(): EtherImporter
    {
        $sites = array_map(
            static fn (Site $site): EtherSite => new EtherSite((string)$site->id, $site->uid, $site->getName(), (string)$site->getBaseUrl(), (bool)$site->primary),
            app(Sites::class)->getAllSites(true)->all(),
        );

        $fields = [];
        foreach (app(Fields::class)->getAllFields() as $field) {
            if (self::isSourceField($field)) {
                $fields[(string)$field->handle] = EtherField::fromSettings((string)$field->handle, self::fieldSettings($field));
            }
        }

        $sources = [];
        // The retained sitemap uses pre-conversion group IDs. Entrify
        // preserves the handle, but assigns a new ID to the section.
        $groups = Schema::hasColumns('categorygroups', ['id', 'handle'])
            ? DB::table('categorygroups')->pluck('id', 'handle')->all()
            : [];
        foreach (app(Sections::class)->getAllSections() as $section) {
            $key = isset($groups[$section->handle]) && count($section->getEntryTypes()) === 1
                ? 'categories:' . $groups[$section->handle]
                : 'sections:' . $section->id;
            foreach ($section->getEntryTypes() as $entryType) {
                $sources[] = $this->source(EtherSource::ENTRY_TYPE, $entryType->uid, $section->name . ' → ' . $entryType->name, $key, $entryType->getFieldLayout());
            }
        }

        $sitemap = Schema::hasTable(self::SITEMAP_TABLE) ? DB::table(self::SITEMAP_TABLE)->get()->map(static fn ($row) => (array)$row)->all() : [];

        return new EtherImporter($sites, EtherSettings::fromArray($this->settings()), $sources, $fields, $sitemap);
    }

    /**
     * What the import would do, without saving anything.
     *
     * @return array{defaults: DefaultsImport, fields: list<array{handle: string, name: string, layouts: list<string>}>, target: SeoField|null, pages: array{checked: int, total: int, withValues: int, saved: int, notes: list<array{note: Note, count: int, examples: list<string>}>}}
     */
    public function preview(): array
    {
        $importer = $this->importer();

        return [
            'defaults' => $importer->defaults(),
            'fields' => $this->fieldUses(),
            'target' => $this->targetField(),
            'pages' => $this->fieldValues($importer, false, self::PREVIEW_PAGES),
        ];
    }

    /**
     * Imports every page's SEO by Ether field values into its LiveHand SEO field.
     *
     * @param callable(int, int): void|null $progress called with (done, total)
     * @return array{checked: int, total: int, withValues: int, saved: int, notes: list<array{note: Note, count: int, examples: list<string>}>}
     */
    public function importFieldValues(?callable $progress = null): array
    {
        return $this->fieldValues($this->importer(), true, null, $progress);
    }

    /**
     * The import, start to finish (the console command and tests use it).
     *
     * @return array{defaults: DefaultsImport, notes: list<Note>, layouts: list<string>, pages: array{checked: int, total: int, withValues: int, saved: int, notes: list<array{note: Note, count: int, examples: list<string>}>}}
     */
    public function run(?callable $progress = null): array
    {
        $import = $this->importer()->defaults();
        $notes = $this->applyDefaults($import);
        $layouts = $this->addFields();
        $pages = $this->importFieldValues($progress);

        return ['defaults' => $import, 'notes' => $notes, 'layouts' => $layouts, 'pages' => $pages];
    }

    public static function isSourceField(FieldInterface $field): bool
    {
        return $field::class === self::FIELD_CLASS
            || ($field instanceof MissingField && $field->expectedType === self::FIELD_CLASS);
    }

    // -----------------------------------------------------------------------

    /**
     * Works out (and with $save, saves) the LiveHand SEO field values of
     * every page that has SEO by Ether field values.
     *
     * @return array{checked: int, total: int, withValues: int, saved: int, notes: list<array{note: Note, count: int, examples: list<string>}>}
     */
    private function fieldValues(EtherImporter $importer, bool $save, ?int $limit = null, ?callable $progress = null): array
    {
        $engine = new SafeTokenEngine();
        $elements = app(\CraftCms\Cms\Element\Elements::class);
        $result = ['checked' => 0, 'total' => 0, 'withValues' => 0, 'saved' => 0, 'notes' => []];
        $notes = [];
        $fields = [];
        $sources = [];
        foreach (self::settingsFields() as $handle => $settings) {
            $fields[$handle] = EtherField::fromSettings($handle, $settings);
        }
        $sites = [];
        foreach (app(Sites::class)->getAllSites(true) as $site) {
            $sites[$site->id] = new EtherSite((string)$site->id, $site->uid, $site->getName(), (string)$site->getBaseUrl(), (bool)$site->primary);
        }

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
            $etherFields = array_filter($layout?->getCustomFields() ?? [], self::isSourceField(...));
            if ($etherFields === [] || !isset($sites[$element->siteId])) {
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
            $sourceKey = self::sourceKey($element);
            $sources[$sourceKey] ??= $this->sourceFor($element);

            $imported = new Overrides();
            foreach ($etherFields as $field) {
                $value = self::storedValue($element, $field);
                if ($value === null || $value === '' || $value === []) {
                    continue;
                }
                $etherField = $fields[$field->handle] ?? EtherField::fromSettings((string)$field->handle, self::fieldSettings($field));
                $renderEther = fn (string $template, array $texts): ?string => $this->renderEther($template, $texts, $element, (string)$field->handle);
                $import = $importer->fieldValue($value, $etherField, $sources[$sourceKey], $sites[$element->siteId], $renderEther, $render, $where, $element->getUrl());
                $imported = self::fill($imported, $import->overrides);
                foreach ($import->notes as $note) {
                    self::countNote($notes, $note, $where);
                }
            }
            if ($imported->isEmpty()) {
                continue;
            }
            $result['withValues']++;

            // (A preview doesn't count this: the import adds the field first.)
            if ($target === null && $save) {
                self::countNote($notes, new Note(Fidelity::Unsupported, '', 'SEO field', 'The page’s field layout has no LiveHand SEO field, so its values weren’t imported.'), $where, 'no-field');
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
     * Renders an SEO by Ether object template for a page as SEO by Ether
     * did: in the page's site, in site template mode, with the page's
     * custom fields (except the SEO field), title, type, section, site and
     * author as the object. Null when it fails.
     *
     * @param list<string> $texts what an editor typed into the title. Craft
     *     runs any code in a template, so they're a variable the template
     *     prints, never a part of it.
     */
    private function renderEther(string $template, array $texts, ElementInterface $element, string $etherHandle): ?string
    {
        $variables = [TitleSegments::TEXTS => $texts];
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if ($field->handle !== $etherHandle && !$field instanceof MissingField) {
                $variables[(string)$field->handle] = $element->getFieldValue((string)$field->handle);
            }
        }
        $variables += ['title' => $element->title ?? null];
        foreach (['type' => 'getType', 'section' => 'getSection', 'site' => 'getSite', 'author' => 'getAuthor'] as $name => $method) {
            if (!array_key_exists($name, $variables) && method_exists($element, $method)) {
                try {
                    $variables[$name] = $element->$method();
                } catch (Throwable) {
                    $variables[$name] = null;
                }
            }
        }

        try {
            return Visitor::of($element->getSite(), static fn () => app(TemplateManager::class)->renderObjectTemplate($template, $variables));
        } catch (Throwable $e) {
            logger()->warning("Couldn’t render SEO by Ether’s template for element {$element->id}: " . $e->getMessage());

            return null;
        }
    }

    private function source(string $kind, string $uid, string $label, string $sitemapKey, FieldLayout $layout): EtherSource
    {
        $etherField = null;
        $handles = [];
        foreach ($layout->getCustomFields() as $field) {
            $handles[] = (string)$field->handle;
            if ($etherField === null && self::isSourceField($field)) {
                $etherField = (string)$field->handle;
            }
        }

        return new EtherSource($kind, $uid, $label, $sitemapKey, $etherField, $handles);
    }

    private static function sourceKey(ElementInterface $element): string
    {
        return match (true) {
            $element instanceof Entry => 'entryType:' . $element->typeId,
            default => 'other',
        };
    }

    private function sourceFor(ElementInterface $element): ?EtherSource
    {
        $layout = $element->getFieldLayout();
        if ($layout === null) {
            return null;
        }

        return match (true) {
            $element instanceof Entry => $this->source(EtherSource::ENTRY_TYPE, $element->getType()->uid, $element->getType()->name, 'sections:' . $element->sectionId, $layout),
            default => null,
        };
    }

    /**
     * SEO by Ether's settings: from the plugin when it's installed (so config
     * file overrides count), else as last stored in project config.
     *
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        $plugin = app(Plugins::class)->getPlugin('seo');
        if ($plugin !== null && str_starts_with($plugin::class, 'ether\\') && $plugin->getSettings() !== null) {
            $settings = $plugin->getSettings();
            if ($settings instanceof \Illuminate\Contracts\Support\Arrayable) {
                return $settings->toArray();
            }
        }
        $stored = app(ProjectConfig::class)->get('plugins.seo.settings');

        // Project config keeps lists of keyed arrays (Ether's title) packed.
        return is_array($stored) ? ProjectConfigHelper::unpackAssociativeArrays($stored) : [];
    }

    /** @return array<string, array<string, mixed>> SEO by Ether fields' settings, by handle */
    private static function settingsFields(): array
    {
        $settings = [];
        foreach (app(Fields::class)->getAllFields() as $field) {
            if (self::isSourceField($field)) {
                $settings[(string)$field->handle] = self::fieldSettings($field);
            }
        }

        return $settings;
    }
}
