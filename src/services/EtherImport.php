<?php

namespace livehand\seo\services;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\commerce\elements\Product;
use craft\db\Query;
use craft\elements\Category;
use craft\elements\Entry;
use craft\fields\MissingField;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\models\FieldLayout;
use craft\models\Site;
use craft\web\View;
use livehand\seo\engine\Import\Ether\EtherField;
use livehand\seo\engine\Import\Ether\EtherImporter;
use livehand\seo\engine\Import\Ether\EtherSettings;
use livehand\seo\engine\Import\Ether\EtherSite;
use livehand\seo\engine\Import\Ether\EtherSource;
use livehand\seo\engine\Import\Seomatic\DefaultsImport;
use livehand\seo\engine\Import\Seomatic\Fidelity;
use livehand\seo\engine\Import\Seomatic\Note;
use livehand\seo\engine\Resolve\ResolveContext;
use livehand\seo\engine\Subject\Overrides;
use livehand\seo\engine\Template\SafeTokenEngine;
use livehand\seo\engine\Template\TemplateSyntaxError;
use livehand\seo\fields\SeoField;
use livehand\seo\helpers\Batches;
use livehand\seo\helpers\Commerce;
use livehand\seo\helpers\SiteContexts;
use livehand\seo\subjects\ElementSubject;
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

    private const SITEMAP_TABLE = '{{%seo_sitemap}}';

    /** Whether there's anything of SEO by Ether's to import: its fields, or its settings. */
    public function hasData(): bool
    {
        foreach (Craft::$app->getFields()->getAllFields() as $field) {
            if (self::isSourceField($field)) {
                return true;
            }
        }

        return $this->etherActive();
    }

    /** Whether SEO by Ether is installed and enabled (and so still outputs tags). */
    public function etherActive(): bool
    {
        return Craft::$app->getPlugins()->isPluginEnabled('seo') && class_exists('ether\\seo\\Seo');
    }

    public function importer(): EtherImporter
    {
        $sites = array_map(
            static fn (Site $site): EtherSite => new EtherSite((string)$site->id, $site->uid, $site->getName(), (string)$site->getBaseUrl(), (bool)$site->primary),
            Craft::$app->getSites()->getAllSites(true),
        );

        $fields = [];
        foreach (Craft::$app->getFields()->getAllFields() as $field) {
            if (self::isSourceField($field)) {
                $fields[(string)$field->handle] = EtherField::fromSettings((string)$field->handle, self::fieldSettings($field));
            }
        }

        $sources = [];
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            foreach ($section->getEntryTypes() as $entryType) {
                $sources[] = $this->source(EtherSource::ENTRY_TYPE, $entryType->uid, $section->name . ' → ' . $entryType->name, 'sections:' . $section->id, $entryType->getFieldLayout());
            }
        }
        foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
            $sources[] = $this->source(EtherSource::CATEGORY_GROUP, $group->uid, $group->name, 'categories:' . $group->id, $group->getFieldLayout());
        }
        foreach (Commerce::productTypes() as $productType) {
            $sources[] = $this->source(EtherSource::PRODUCT_TYPE, (string)$productType->uid, (string)$productType->name, 'productTypes:' . $productType->id, $productType->getFieldLayout());
        }

        $sitemap = Craft::$app->getDb()->tableExists(self::SITEMAP_TABLE) ? (new Query())->from(self::SITEMAP_TABLE)->all() : [];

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
        $elements = Craft::$app->getElements();
        $result = ['checked' => 0, 'total' => 0, 'withValues' => 0, 'saved' => 0, 'notes' => []];
        $notes = [];
        $fields = [];
        $sources = [];
        foreach (self::settingsFields() as $handle => $settings) {
            $fields[$handle] = EtherField::fromSettings($handle, $settings);
        }
        $sites = [];
        foreach (Craft::$app->getSites()->getAllSites(true) as $site) {
            $sites[$site->id] = new EtherSite((string)$site->id, $site->uid, $site->getName(), (string)$site->getBaseUrl(), (bool)$site->primary);
        }

        $queries = [];
        foreach (self::elementTypes() as $elementType) {
            $queries[] = $elementType::find()->site('*')->unique(false)->status(null)->drafts(false)->revisions(false)->provisionalDrafts(false);
        }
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
                $etherFields = array_filter($layout?->getCustomFields() ?? [], self::isSourceField(...));
                if ($etherFields === [] || !isset($sites[$element->siteId])) {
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
                $sourceKey = self::sourceKey($element);
                $sources[$sourceKey] ??= $this->sourceFor($element);

                $imported = new Overrides();
                foreach ($etherFields as $field) {
                    $value = self::storedValue($element, $field);
                    if ($value === null || $value === '' || $value === []) {
                        continue;
                    }
                    $etherField = $fields[$field->handle] ?? EtherField::fromSettings((string)$field->handle, self::fieldSettings($field));
                    $renderEther = fn (string $template): ?string => $this->renderEther($template, $element, (string)$field->handle);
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
     * Renders an SEO by Ether object template for a page as SEO by Ether
     * did: in the page's site, in site template mode, with the page's
     * custom fields (except the SEO field), title, type, section, site and
     * author as the object. Null when it fails.
     */
    private function renderEther(string $template, ElementInterface $element, string $etherHandle): ?string
    {
        $variables = [];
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

        $sitesService = Craft::$app->getSites();
        $view = Craft::$app->getView();
        $currentSite = $sitesService->getCurrentSite();
        $mode = $view->getTemplateMode();
        try {
            $site = $element->getSite();
            $sitesService->setCurrentSite($site);
            $view->setTemplateMode(View::TEMPLATE_MODE_SITE);

            // Twig's globals were set for the site Craft started in, so the
            // page's own site goes in as variables (as a request to it had).
            return $view->renderObjectTemplate($template, $variables, [
                'currentSite' => $site,
                'siteName' => $site->getName(),
                'siteUrl' => $site->getBaseUrl(),
            ]);
        } catch (Throwable $e) {
            Craft::warning("Couldn’t render SEO by Ether’s template for element {$element->id}: " . $e->getMessage(), __METHOD__);

            return null;
        } finally {
            $sitesService->setCurrentSite($currentSite);
            $view->setTemplateMode($mode);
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
            $element instanceof Category => 'group:' . $element->groupId,
            $element instanceof Product => 'productType:' . $element->typeId,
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
            $element instanceof Category => $this->source(EtherSource::CATEGORY_GROUP, $element->getGroup()->uid, $element->getGroup()->name, 'categories:' . $element->groupId, $layout),
            $element instanceof Product => $this->source(EtherSource::PRODUCT_TYPE, (string)$element->getType()->uid, (string)$element->getType()->name, 'productTypes:' . $element->typeId, $layout),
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
        $plugin = Craft::$app->getPlugins()->getPlugin('seo');
        if ($plugin !== null && str_starts_with($plugin::class, 'ether\\') && $plugin->getSettings() !== null) {
            return $plugin->getSettings()->toArray();
        }
        $stored = Craft::$app->getProjectConfig()->get('plugins.seo.settings');

        // Project config keeps lists of keyed arrays (Ether's title) packed.
        return is_array($stored) ? ProjectConfigHelper::unpackAssociativeArrays($stored) : [];
    }

    /** @return array<string, array<string, mixed>> SEO by Ether fields' settings, by handle */
    private static function settingsFields(): array
    {
        $settings = [];
        foreach (Craft::$app->getFields()->getAllFields() as $field) {
            if (self::isSourceField($field)) {
                $settings[(string)$field->handle] = self::fieldSettings($field);
            }
        }

        return $settings;
    }
}
