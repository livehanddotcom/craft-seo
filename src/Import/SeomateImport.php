<?php

declare(strict_types=1);

namespace LiveHand\Seo\Import;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Queries\AssetQuery;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Field\Assets as AssetsField;
use CraftCms\Cms\Field\BaseRelationField;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\MissingField;
use CraftCms\Cms\Field\Table;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Section\Sections;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use LiveHand\Seo\Engine\Import\Seomate\SeomateImporter;
use LiveHand\Seo\Engine\Import\Seomate\SeomateSite;
use LiveHand\Seo\Engine\Import\Seomate\SeomateSource;
use LiveHand\Seo\Engine\Import\Seomatic\DefaultsImport;
use LiveHand\Seo\Engine\Import\Seomatic\Note;
use Stringable;
use Throwable;

/**
 * Imports SEOMate's config (config/craft/seomate.php) as LiveHand SEO defaults.
 *
 * SEOMate keeps no values of its own: its field profiles read the site's
 * own fields, which stay where they are. So the import is defaults only,
 * and works whether or not SEOMate is still installed (its config file is
 * read directly).
 */
class SeomateImport extends PluginImport
{
    public const SOURCE_NAME = 'SEOMate';

    private const HANDLE = 'seomate';

    /** Whether there's a SEOMate config to import. */
    public function hasData(): bool
    {
        return $this->config() !== [];
    }

    public function defaults(): DefaultsImport
    {
        return $this->importer()->defaults();
    }

    /** Whether SEOMate is installed and enabled (and so still outputs tags). */
    public function seomateActive(): bool
    {
        return app(Plugins::class)->isPluginEnabled(self::HANDLE) && class_exists('vaersaagod\\seomate\\SEOMate');
    }

    public function importer(): SeomateImporter
    {
        $sites = array_map(
            static fn (Site $site): SeomateSite => new SeomateSite($site->uid, $site->handle, $site->getName()),
            app(Sites::class)->getAllSites(true)->all(),
        );

        $sources = [];
        $singleTypes = [];
        foreach (app(Sections::class)->getAllSections() as $section) {
            $types = $section->getEntryTypes();
            $keys = ["section:{$section->handle}"];
            if (count($types) === 1) {
                $singleTypes[$section->handle] = true;
                $keys[] = "categoryGroup:{$section->handle}";
            }
            foreach ($types as $entryType) {
                $sources[] = new SeomateSource(
                    SeomateSource::ENTRY_TYPE,
                    $entryType->uid,
                    $section->name . ' → ' . $entryType->name,
                    ["entryType:{$entryType->handle}", ...$keys, (string)$entryType->handle, (string)$section->handle],
                    (string)$section->handle,
                    self::fields($entryType->getFieldLayout()),
                );
            }
        }

        // Entrify keeps the group handle on the converted section. Translate
        // only unambiguous targets, preserving filters for the import notes.
        $config = $this->config();
        foreach ((array)($config['sitemapConfig']['elements'] ?? []) as $key => $definition) {
            if (!is_string($definition['elementType'] ?? null) || !str_ends_with($definition['elementType'], '\\Category')) {
                continue;
            }
            $criteria = (array)($definition['criteria'] ?? []);
            $criteria['section'] = array_values(array_filter((array)($criteria['group'] ?? []),
                static fn ($handle) => is_string($handle) && isset($singleTypes[$handle])));
            unset($criteria['group']);
            $definition['criteria'] = $criteria;
            $definition['elementType'] = Entry::class;
            $config['sitemapConfig']['elements'][$key] = $definition;
        }

        return new SeomateImporter($config, $sites, $sources, self::contextValue(...));
    }

    /**
     * What the import would do, without saving anything.
     *
     * @return array{defaults: DefaultsImport}
     */
    public function preview(): array
    {
        return ['defaults' => $this->importer()->defaults()];
    }

    /**
     * The import (the control panel, console command and tests use it).
     *
     * @return array{defaults: DefaultsImport, notes: list<Note>}
     */
    public function run(): array
    {
        $import = $this->importer()->defaults();

        return ['defaults' => $import, 'notes' => $this->applyDefaults($import)];
    }

    /** SEOMate keeps no values in fields of its own. */
    public static function isSourceField(FieldInterface $field): bool
    {
        return false;
    }

    // -----------------------------------------------------------------------

    /**
     * SEOMate's settings, from config/craft/seomate.php, or config/seomate.php
     * where the file hasn't been moved yet (Craft's multi-environment
     * configs apply). SEOMate has no settings screen, so that's all of them.
     *
     * @return array<string, mixed>
     */
    private function config(): array
    {
        try {
            $file = config_path('craft/seomate.php');
            $config = is_file($file) ? require $file : config('seomate', []);
            if (is_array($config) && array_key_exists('*', $config)) {
                // Craft 5 merged matching environment fragments in file order.
                $merged = [];
                foreach ($config as $environment => $values) {
                    if ($environment === '*' || str_contains(app()->environment(), (string)$environment)) {
                        $merged = \CraftCms\Cms\Support\Arr::merge($merged, (array)$values);
                    }
                }
                return $merged;
            }
            return is_array($config) ? $config : [];
        } catch (Throwable $e) {
            logger()->warning('Couldn’t read SEOMate’s config: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * A layout's custom fields as the importer sorts them.
     *
     * @return array<string, string>
     */
    private static function fields(?FieldLayout $layout): array
    {
        $fields = [];
        foreach ($layout?->getCustomFields() ?? [] as $field) {
            $fields[(string)$field->handle] = match (true) {
                $field instanceof AssetsField => SeomateSource::FIELD_IMAGE,
                $field instanceof Matrix, $field instanceof BaseRelationField, $field instanceof Table, $field instanceof MissingField => SeomateSource::FIELD_OTHER,
                default => SeomateSource::FIELD_TEXT,
            };
        }

        return $fields;
    }

    /**
     * A defaultMeta path ("globalSeo.seoDescription") in a site: a field of
     * a global set, or of a single (Craft can preload singles into
     * templates). The text, or an image's asset ID.
     */
    private static function contextValue(string $path, SeomateSite $site, string $type): ?string
    {
        $parts = explode('.', $path);
        if (count($parts) !== 2) {
            return null;
        }
        [$handle, $fieldHandle] = $parts;
        $craftSite = app(Sites::class)->getSiteByUid($site->uid);
        $section = app(Sections::class)->getSectionByHandle($handle);
        $element = $section?->type === \CraftCms\Cms\Section\Enums\SectionType::Single
            ? Entry::find()->section($handle)->siteId($craftSite->id)->one() : null;
        if ($element === null || $element->getFieldLayout()?->getFieldByHandle($fieldHandle) === null) {
            return null;
        }
        $value = $element->getFieldValue($fieldHandle);

        if ($type === SeomateSource::FIELD_IMAGE) {
            $asset = $value instanceof AssetQuery ? (clone $value)->kind('image')->one() : null;

            return $asset instanceof Asset ? (string)$asset->id : null;
        }
        if (is_scalar($value) || $value instanceof Stringable) {
            $text = trim(html_entity_decode(strip_tags((string)preg_replace('~(</p>|<br\s*/?>)~i', '$1 ', (string)$value)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            return $text === '' ? null : (string)preg_replace('/\s+/u', ' ', $text);
        }

        return null;
    }
}
