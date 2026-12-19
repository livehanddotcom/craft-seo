<?php

namespace livehand\seo\services;

use Craft;
use craft\base\FieldInterface;
use craft\elements\Asset;
use craft\elements\db\AssetQuery;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\fields\Assets as AssetsField;
use craft\fields\BaseRelationField;
use craft\fields\Matrix;
use craft\fields\MissingField;
use craft\fields\Table;
use craft\models\FieldLayout;
use craft\models\Section;
use craft\models\Site;
use livehand\seo\engine\Import\Seomate\SeomateImporter;
use livehand\seo\engine\Import\Seomate\SeomateSite;
use livehand\seo\engine\Import\Seomate\SeomateSource;
use livehand\seo\engine\Import\Seomatic\DefaultsImport;
use livehand\seo\engine\Import\Seomatic\Note;
use livehand\seo\helpers\Commerce;
use Stringable;
use Throwable;

/**
 * Imports SEOMate's config (config/seomate.php) as LiveHand SEO defaults.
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

    /** Whether SEOMate is installed and enabled (and so still outputs tags). */
    public function seomateActive(): bool
    {
        return Craft::$app->getPlugins()->isPluginEnabled(self::HANDLE) && class_exists('vaersaagod\\seomate\\SEOMate');
    }

    public function importer(): SeomateImporter
    {
        $sites = array_map(
            static fn (Site $site): SeomateSite => new SeomateSite($site->uid, $site->handle, $site->getName()),
            Craft::$app->getSites()->getAllSites(true),
        );

        $sources = [];
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            foreach ($section->getEntryTypes() as $entryType) {
                $sources[] = new SeomateSource(
                    SeomateSource::ENTRY_TYPE,
                    $entryType->uid,
                    $section->name . ' → ' . $entryType->name,
                    ["entryType:{$entryType->handle}", "section:{$section->handle}", (string)$entryType->handle, (string)$section->handle],
                    (string)$section->handle,
                    self::fields($entryType->getFieldLayout()),
                );
            }
        }
        foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
            $sources[] = new SeomateSource(SeomateSource::CATEGORY_GROUP, $group->uid, $group->name, ["categoryGroup:{$group->handle}", (string)$group->handle], (string)$group->handle, self::fields($group->getFieldLayout()));
        }
        foreach (Commerce::productTypes() as $productType) {
            $sources[] = new SeomateSource(SeomateSource::PRODUCT_TYPE, (string)$productType->uid, (string)$productType->name, ["productType:{$productType->handle}", (string)$productType->handle], (string)$productType->handle, self::fields($productType->getFieldLayout()));
        }

        return new SeomateImporter($this->config(), $sites, $sources, self::contextValue(...));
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
     * SEOMate's settings, from config/seomate.php (Craft's multi-environment
     * configs apply). SEOMate has no settings screen, so that's all of them.
     *
     * @return array<string, mixed>
     */
    private function config(): array
    {
        try {
            return Craft::$app->getConfig()->getConfigFromFile(self::HANDLE);
        } catch (Throwable $e) {
            Craft::warning('Couldn’t read config/seomate.php: ' . $e->getMessage(), __METHOD__);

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
        $craftSite = Craft::$app->getSites()->getSiteByUid($site->uid);
        if ($craftSite === null) {
            return null;
        }
        $element = Craft::$app->getGlobals()->getSetByHandle($handle, $craftSite->id);
        if (!$element instanceof GlobalSet) {
            $section = Craft::$app->getEntries()->getSectionByHandle($handle);
            $element = $section?->type === Section::TYPE_SINGLE ? Entry::find()->section($handle)->site($craftSite)->one() : null;
        }
        if ($element === null || $element->getFieldLayout()?->getFieldByHandle($fieldHandle) === null) {
            return null;
        }
        $value = $element->getFieldValue($fieldHandle);

        if ($type === SeomateSource::FIELD_IMAGE) {
            $asset = $value instanceof AssetQuery ? (clone $value)->kind(Asset::KIND_IMAGE)->one() : null;

            return $asset instanceof Asset ? (string)$asset->id : null;
        }
        if (is_scalar($value) || $value instanceof Stringable) {
            $text = trim(html_entity_decode(strip_tags((string)preg_replace('~(</p>|<br\s*/?>)~i', '$1 ', (string)$value)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            return $text === '' ? null : (string)preg_replace('/\s+/u', ' ', $text);
        }

        return null;
    }
}
