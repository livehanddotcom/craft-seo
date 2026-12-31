<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Lightswitch;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Site\Data\Site;
use LiveHand\Seo\Engine\Resolve\Layers\TemplateLayer;
use LiveHand\Seo\Engine\Schema\Paywall;
use LiveHand\Seo\Plugin;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Field\Assets as AssetsField;
use LiveHand\Seo\Engine\Template\SafeTokenEngine;
use LiveHand\Seo\Engine\Template\TemplateSyntaxError;
use LiveHand\Seo\Engine\Resolve\ResolveContext;
use LiveHand\Seo\Cp\Text;
use LiveHand\Seo\Cp\MappableFields;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Table;
use LiveHand\Seo\Engine\Document\SeoDocument;
use LiveHand\Seo\Engine\Document\TwitterCard;
use LiveHand\Seo\Engine\Document\Verification;
use LiveHand\Seo\Engine\Schema\EntityTemplate;
use LiveHand\Seo\Engine\Schema\JsonLdError;
use LiveHand\Seo\Engine\Schema\JsonLdTemplate;
use LiveHand\Seo\Engine\Schema\PageType;

final class Defaults
{
    public const CONFIG_KEY = 'livehandSeo.defaults';
    public const PAYWALL_YES = 'yes';
    public const PAYWALL_NO = 'no';
    public const PAYWALL_FIELD = 'field:';
    public const PAYWALL_SECTIONS_MAX = 500;
    public const SCHEMA_PROPERTIES = 'schemaProperties';
    public const SCHEMA_LISTS = 'schemaLists';
    public const IMAGE_REF_FIELD = 'field:';
    public const IMAGE_REF_ASSET = 'asset:';
    public const IMAGE_REF_SOURCE = 'source:image';
    public const SOURCE_IMAGE_KEY = 'sourceImage';
    public const SITE_OVERRIDES = 'siteOverrides';
    public const SITE_OVERRIDE_KEYS = [
        'title', 'description', 'ogTitle', 'ogDescription', 'ogType', 'twitterCard',
        'ogImage', 'ogImageField',
        'noindex', 'nofollow', 'excludeFromSitemap', 'excludeFromMarkdown',
    ];
    public const FLAGS = ['noindex', 'nofollow', 'excludeFromSitemap', 'excludeFromMarkdown'];
    public const SCHEMA_KEYS = ['schemaType', 'jsonLd', 'paywall', 'paywallSections'];
    public const JSON_LD_MAX = 20000;
    public const TEXT_KEYS = ['siteName', 'ogImage', 'ogImageField'];
    public const VERIFICATION = TemplateLayer::VERIFICATION_KEY;
    public const SITE_NAME_MAX = 100;
    public const OG_TYPES = ['website', 'article', 'profile', 'book'];
    public const KIND_ENTRY_TYPES = 'entryTypes';

    public function typeDefaults(Entry $element): array
    {
        return $this->getEntryTypeDefaults($element->getType()->uid, $element->getSite()->uid);
    }

    public function builtInSiteDefaults(): array
    {
        // The separator is literal text inside a quoted template string.
        $separator = addcslashes(Plugin::settings()->titleSeparator, '"\\');

        return [
            'title' => '{entry.title|suffix(" ' . $separator . ' ")}{site.name}',
            'ogTitle' => '{entry.title}',
        ];
    }

    public function effectiveSiteDefaults(Site $site): array
    {
        return array_merge($this->builtInSiteDefaults(), $this->getSiteDefaults($site->uid));
    }

    public function getSiteDefaults(string $siteUid): array
    {
        return $this->read(".sites.{$siteUid}");
    }

    public function siteName(Site $site): string
    {
        $name = $this->getSiteDefaults($site->uid)['siteName'] ?? null;

        return is_string($name) && trim($name) !== '' ? $name : $site->getName();
    }

    public function getEntryTypeDefaults(string $entryTypeUid, ?string $siteUid = null): array
    {
        return $this->withSiteOverrides($this->read(".entryTypes.{$entryTypeUid}"), self::KIND_ENTRY_TYPES, $entryTypeUid, $siteUid);
    }

    public function getSiteOverrides(string $siteUid, string $kind, string $uid): array
    {
        return $this->read('.' . self::SITE_OVERRIDES . ".{$siteUid}.{$kind}.{$uid}");
    }

    private function withSiteOverrides(array $shared, string $kind, string $uid, ?string $siteUid): array
    {
        if ($siteUid === null) {
            return $shared;
        }
        $own = array_intersect_key($this->getSiteOverrides($siteUid, $kind, $uid), array_flip(self::SITE_OVERRIDE_KEYS));
        if ($own === []) {
            return $shared;
        }
        // An image of its own replaces the shared one and the shared field,
        // and the other way round, so a site's choice isn't hidden behind
        // the shared one (the field is tried before the image).
        if (isset($own['ogImage']) || isset($own['ogImageField'])) {
            unset($shared['ogImage'], $shared['ogImageField']);
        }

        return $own + $shared;
    }

    public static function layerConfig(array $config): array
    {
        $refs = [];
        if (is_string($config['ogImageField'] ?? null) && $config['ogImageField'] !== '') {
            $refs[] = self::IMAGE_REF_FIELD . $config['ogImageField'];
        }
        if (($config[self::SOURCE_IMAGE_KEY] ?? false) === true) {
            $refs[] = self::IMAGE_REF_SOURCE;
        }
        if (is_string($config['ogImage'] ?? null) && $config['ogImage'] !== '') {
            $refs[] = self::IMAGE_REF_ASSET . $config['ogImage'];
        }
        unset($config['ogImageField'], $config['siteName'], $config[self::SOURCE_IMAGE_KEY]);
        $config[TemplateLayer::IMAGE_KEY] = $refs;

        return $config;
    }

    public function paywall(Entry $element): ?Paywall
    {
        $type = $this->typeDefaults($element);
        $site = $this->getSiteDefaults($element->getSite()->uid);
        $mode = $type['paywall'] ?? $site['paywall'] ?? null;
        if (!is_string($mode) || $mode === self::PAYWALL_NO) {
            return null;
        }
        if ($mode !== self::PAYWALL_YES) {
            $path = str_starts_with($mode, self::PAYWALL_FIELD) ? substr($mode, strlen(self::PAYWALL_FIELD)) : '';
            [$owner, $field] = FieldPath::find($element, $path) ?? [null, null];
            if (!$field instanceof Lightswitch || $owner->getFieldValue((string)$field->handle) !== true) {
                return null;
            }
        }

        return Paywall::fromSelectors((string)($type['paywallSections'] ?? $site['paywallSections'] ?? ''));
    }

    /**
     * For a page without a description or a picture: the names of the fields its defaults take
     * them from, so that the advice can name the empty one ("Fill in “Summary”").
     *
     * @return array{description?: string, image?: string}
     */
    public function emptyFields(Entry $element, SeoDocument $document): array
    {
        if (trim((string)$document->description) !== '' && $document->openGraph?->image !== null) {
            return [];
        }
        $names = self::fieldNames($element->getFieldLayout(), static fn (): bool => true);
        $type = $this->typeDefaults($element);
        $fields = [];
        foreach ([$type, $this->effectiveSiteDefaults($element->getSite())] as $config) {
            foreach (self::fieldsIn($config['description'] ?? null) as $path) {
                if (isset($names[$path])) {
                    $fields['description'] = $names[$path];
                    break 2;
                }
            }
        }
        $image = $type['ogImageField'] ?? null;
        if (is_string($image) && isset($names[$image])) {
            $fields['image'] = $names[$image];
        }

        return $fields;
    }

    /**
     * What a template reads of the page itself, by path, in order: "summary" for {entry.summary}.
     *
     * @return list<string>
     */
    private static function fieldsIn(mixed $template): array
    {
        if (!is_string($template) || $template === '') {
            return [];
        }
        try {
            $values = (new SafeTokenEngine())->compile($template)->dependencies();
        } catch (TemplateSyntaxError) {
            return []; // hand-edited project config
        }

        return array_values(array_map(
            static fn (string $value): string => substr($value, (int)strpos($value, '.') + 1),
            array_filter($values, static fn (string $value): bool => str_contains($value, '.') && !str_starts_with($value, 'site.')),
        ));
    }

    public function excludesFromMarkdown(Entry $element): bool
    {
        $value = $this->typeDefaults($element)['excludeFromMarkdown'] ?? null;
        if (is_bool($value)) {
            return $value;
        }

        return ($this->getSiteDefaults($element->getSite()->uid)['excludeFromMarkdown'] ?? false) === true;
    }

    public function excludesFromSitemap(Entry $element): bool
    {
        $value = $this->typeDefaults($element)['excludeFromSitemap'] ?? null;

        return is_bool($value) ? $value : $this->siteExcludesFromSitemap($element->getSite());
    }

    /** The same for pages without an entry: only the site has a default for them. */
    public function siteExcludesFromSitemap(Site $site): bool
    {
        return ($this->getSiteDefaults($site->uid)['excludeFromSitemap'] ?? false) === true;
    }

    public static function schemaLists(array $values): array
    {
        $stored = $values[self::SCHEMA_LISTS] ?? null;
        $lists = [];
        foreach (self::listsInput(is_array($stored) ? $stored : []) as $path => $list) {
            if (is_string($path) && is_string($list['field'] ?? null)) {
                $items = [];
                foreach (is_array($list['items'] ?? null) ? self::flatten($list['items']) : [] as $itemPath => $column) {
                    if (is_string($column)) {
                        $items[$itemPath] = $column;
                    }
                }
                $lists[$path] = ['field' => $list['field'], 'items' => $items];
            }
        }

        return $lists;
    }

    private static function listsInput(array $lists): array
    {
        foreach ($lists as $path => $list) {
            if (is_array($list) && is_array($list['items'] ?? null)) {
                $lists[$path]['items'] = self::flatten($list['items']);
            }
        }

        return $lists;
    }

    public static function schemaProperties(array $values): array
    {
        $stored = $values[self::SCHEMA_PROPERTIES] ?? null;
        $flat = [];
        foreach (is_array($stored) ? self::flatten($stored) : [] as $path => $value) {
            if (is_string($value)) {
                $flat[$path] = $value;
            }
        }

        return $flat;
    }

    private static function flatten(array $nested, string $prefix = ''): array
    {
        $flat = [];
        foreach ($nested as $key => $value) {
            $path = $prefix === '' ? (string)$key : "{$prefix}.{$key}";
            if (is_array($value)) {
                $flat += self::flatten($value, $path);
            } else {
                $flat[$path] = $value;
            }
        }

        return $flat;
    }

    /** Defaults which decide whether a page's text can be published. */
    public const TEXT_RULES = ['excludeFromMarkdown', 'paywall', 'noindex'];

    public function fullTextRules(): array
    {
        $rules = [];
        $walk = static function(array $values, string $path) use (&$walk, &$rules): void {
            foreach ($values as $key => $value) {
                if (is_array($value)) {
                    $walk($value, "{$path}{$key}.");
                } elseif (in_array($key, self::TEXT_RULES, true)) {
                    $rules[$path . $key] = $value;
                }
            }
        };
        $stored = app(ProjectConfig::class)->get(self::CONFIG_KEY);
        $walk(is_array($stored) ? $stored : [], '');
        ksort($rules);

        return $rules;
    }

    private function read(string $path): array
    {
        $value = app(ProjectConfig::class)->get(self::CONFIG_KEY . $path);

        return is_array($value) ? $value : [];
    }

    public static function imageFields(?FieldLayout $layout): array
    {
        return self::fieldNames($layout, static fn (?FieldInterface $field) => $field instanceof AssetsField);
    }

    public function examples(array $templates, ?Entry $element): array
    {
        if ($element === null) {
            return [];
        }

        $engine = new SafeTokenEngine();
        $context = new ResolveContext(new Page($element), app(Documents::class)->context($element->getSite()));
        $examples = [];

        foreach (['title', 'description', 'ogTitle', 'ogDescription'] as $key) {
            $template = $templates[$key] ?? null;
            if (!is_string($template) || trim($template) === '') {
                continue;
            }
            try {
                $examples[$key] = Visitor::of($element->getSite(), static fn () => $engine->compile($template)->render($context));
            } catch (TemplateSyntaxError) {
                // shown as a validation error instead
            }
        }

        return $examples;
    }

    public function saveSiteDefaults(string $siteUid, array $defaults): void
    {
        $this->write(".sites.{$siteUid}", $defaults, 'Update SEO defaults for a site');
    }

    public function copySiteDefaults(string $fromSiteUid, array $siteUids, array $keys): array
    {
        $source = $this->getSiteDefaults($fromSiteUid);
        $changed = [];
        foreach (array_unique($siteUids) as $siteUid) {
            if ($siteUid === $fromSiteUid) {
                continue;
            }
            $before = $this->getSiteDefaults($siteUid);
            $after = $before;
            foreach ($keys as $key) {
                if (array_key_exists($key, $source)) {
                    $after[$key] = $source[$key];
                } else {
                    unset($after[$key]);
                }
            }
            if (self::clean($after) == self::clean($before)) {
                continue;
            }
            $this->saveSiteDefaults($siteUid, $after);
            $changed[] = $siteUid;
        }

        return $changed;
    }

    public function saveSiteOverrides(string $siteUid, string $kind, string $uid, array $values): void
    {
        $values = array_intersect_key($values, array_flip(self::SITE_OVERRIDE_KEYS));
        $this->write('.' . self::SITE_OVERRIDES . ".{$siteUid}.{$kind}.{$uid}", $values, 'Update SEO defaults for one site');
    }

    public function allSiteOverrides(): array
    {
        $all = [];
        foreach ($this->read('.' . self::SITE_OVERRIDES) as $siteUid => $kinds) {
            foreach (is_array($kinds) ? $kinds : [] as $kind => $types) {
                foreach (is_array($types) ? $types : [] as $uid => $values) {
                    if (is_array($values) && $values !== []) {
                        $all[(string)$siteUid][(string)$kind][(string)$uid] = $values;
                    }
                }
            }
        }

        return $all;
    }

    public function sitesWithOverrides(string $kind, string $uid): array
    {
        $sites = [];
        foreach ($this->allSiteOverrides() as $siteUid => $kinds) {
            if (isset($kinds[$kind][$uid])) {
                $sites[] = $siteUid;
            }
        }

        return $sites;
    }

    public static function lightswitchFields(?FieldLayout $layout): array
    {
        return self::fieldNames($layout, static fn (?FieldInterface $field) => $field instanceof Lightswitch);
    }

    /**
     * @param \Closure(?FieldInterface): bool $filter
     * @return array<string,string> By path
     */
    public static function fieldNames(?FieldLayout $layout, \Closure $filter): array
    {
        $names = [];
        foreach (FieldPath::all($layout) as $path => [$field, $name]) {
            if ($filter($field)) {
                $names[$path] = $name;
            }
        }

        return $names;
    }

    public function saveEntryTypeDefaults(string $entryTypeUid, array $defaults): void
    {
        $this->write(".entryTypes.{$entryTypeUid}", $defaults, 'Update SEO defaults for an entry type');
    }

    public function validate(array $values, ?FieldLayout $layout = null, ?PageType $defaultType = null): array
    {
        $errors = [];
        $engine = new SafeTokenEngine();

        foreach (['title', 'description', 'ogTitle', 'ogDescription'] as $key) {
            $template = $values[$key] ?? null;
            if (!is_string($template)) {
                continue;
            }
            try {
                $engine->compile($template);
            } catch (TemplateSyntaxError $e) {
                $errors[$key] = Text::t('{reason} (character {column})', [
                    'reason' => $e->reason,
                    'column' => $e->column(),
                ]);
            }
        }

        if (isset($values['ogType']) && !in_array($values['ogType'], self::OG_TYPES, true)) {
            $errors['ogType'] = Text::t('Choose one of the listed types.');
        }
        if (isset($values['twitterCard']) && !in_array($values['twitterCard'], TwitterCard::CARD_TYPES, true)) {
            $errors['twitterCard'] = Text::t('Choose one of the listed card types.');
        }
        $pageType = isset($values['schemaType']) ? PageType::tryFrom((string)$values['schemaType']) : null;
        if (isset($values['schemaType']) && $pageType === null) {
            $errors['schemaType'] = Text::t('Choose one of the listed types.');
        }
        $pageType ??= isset($values['schemaType']) ? null : $defaultType;
        if ($pageType !== null && $pageType->isEntity()) {
            foreach (EntityTemplate::errors($pageType, self::schemaProperties($values), $engine) as $path => $message) {
                $errors[self::SCHEMA_PROPERTIES . '.' . $path] = Text::t($message);
            }
            $lists = self::schemaLists($values);
            foreach (EntityTemplate::listErrors($pageType, $lists) as $path => $message) {
                $errors[self::SCHEMA_LISTS . '.' . $path] = Text::t($message);
            }
            // Fields and columns the entry type has.
            if ($layout !== null) {
                $available = self::listFields($layout);
                foreach ($lists as $path => $list) {
                    if (isset($errors[self::SCHEMA_LISTS . '.' . $path])) {
                        continue;
                    }
                    if (!isset($available[$list['field']])) {
                        $errors[self::SCHEMA_LISTS . '.' . $path] = Text::t('Choose one of the listed fields.');
                        continue;
                    }
                    foreach ($list['items'] as $itemPath => $column) {
                        $key = self::SCHEMA_LISTS . ".{$path}.items.{$itemPath}";
                        if (!isset($errors[$key]) && !isset($available[$list['field']]['columns'][$column])) {
                            $errors[$key] = Text::t('Choose one of {field}’s columns.', ['field' => $available[$list['field']]['name']]);
                        }
                    }
                }
            }
        }
        if (isset($values['siteName'])) {
            $name = (string)$values['siteName'];
            if (mb_strlen($name) > self::SITE_NAME_MAX) {
                $errors['siteName'] = Text::t('Keep it under {max} characters.', ['max' => self::SITE_NAME_MAX]);
            } elseif (preg_match('/[\r\n]/', $name)) {
                $errors['siteName'] = Text::t('Use one line.');
            }
        }
        foreach ((array)($values[self::VERIFICATION] ?? []) as $service => $code) {
            if (!is_string($code) || Verification::code($code) === null) {
                $errors[self::VERIFICATION . '.' . $service] = Text::t('Paste the code, or the whole <meta> tag the service gives you.');
            }
        }
        if (isset($values['ogImage']) && !Asset::find()->uid((string)$values['ogImage'])->site('*')->one() instanceof Asset) {
            $errors['ogImage'] = Text::t('Choose an image.');
        }
        if (isset($values['ogImageField']) && !isset(self::imageFields($layout)[(string)$values['ogImageField']])) {
            $errors['ogImageField'] = Text::t('Choose one of the listed fields.');
        }
        if (isset($values['paywall'])) {
            $paywall = (string)$values['paywall'];
            $field = str_starts_with($paywall, self::PAYWALL_FIELD) ? substr($paywall, strlen(self::PAYWALL_FIELD)) : null;
            if (!in_array($paywall, [self::PAYWALL_YES, self::PAYWALL_NO], true) && ($field === null || !isset(self::lightswitchFields($layout)[$field]))) {
                $errors['paywall'] = Text::t('Choose one of the listed options.');
            }
        }
        if (isset($values['paywallSections'])) {
            $sections = (string)$values['paywallSections'];
            $invalid = Paywall::invalid($sections);
            if (mb_strlen($sections) > self::PAYWALL_SECTIONS_MAX) {
                $errors['paywallSections'] = Text::t('Keep it under {max} characters.', ['max' => self::PAYWALL_SECTIONS_MAX]);
            } elseif ($invalid !== []) {
                $errors['paywallSections'] = Text::t('Google only accepts class names, like .premium. Not: {list}', ['list' => implode(' ', $invalid)]);
            }
        }
        if (isset($values['jsonLd'])) {
            $json = (string)$values['jsonLd'];
            if (mb_strlen($json) > self::JSON_LD_MAX) {
                $errors['jsonLd'] = Text::t('Keep it under {max} characters.', ['max' => self::JSON_LD_MAX]);
            } else {
                try {
                    JsonLdTemplate::compile($json, $engine);
                } catch (JsonLdError $e) {
                    $errors['jsonLd'] = $e->getMessage();
                }
            }
        }

        return $errors;
    }

    public static function clean(array $values, ?PageType $defaultType = null): array
    {
        $clean = [];
        foreach (array_keys(TemplateLayer::CONFIG_FIELDS) as $key) {
            $value = $values[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $clean[$key] = trim($value);
            }
        }
        foreach (self::FLAGS as $key) {
            if (is_bool($values[$key] ?? null)) {
                $clean[$key] = $values[$key];
            }
        }
        foreach (self::SCHEMA_KEYS as $key) {
            $value = $values[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $clean[$key] = trim(str_replace(["\r\n", "\r"], "\n", $value));
            }
        }
        foreach (self::TEXT_KEYS as $key) {
            $value = $values[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $clean[$key] = trim($value);
            }
        }
        // Site verification codes: the code from a pasted <meta> tag, or
        // what was typed (validate() says when it isn't a code).
        $codes = [];
        $posted = is_array($values[self::VERIFICATION] ?? null) ? $values[self::VERIFICATION] : [];
        foreach (array_keys(Verification::SERVICES) as $service) {
            $value = $posted[$service] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $codes[$service] = Verification::code($value) ?? trim($value);
            }
        }
        if ($codes !== []) {
            $clean[self::VERIFICATION] = $codes;
        }

        // Mapped properties, for the chosen entity type only. The defaults
        // screen posts them per type ([type][path]); stored config is nested.
        $type = isset($clean['schemaType']) ? PageType::tryFrom($clean['schemaType']) : $defaultType;
        $posted = is_array($values[self::SCHEMA_PROPERTIES] ?? null) ? $values[self::SCHEMA_PROPERTIES] : [];
        if ($type !== null && $type->isEntity()) {
            $flat = self::isPerType($posted) ? (is_array($posted[$type->value] ?? null) ? $posted[$type->value] : []) : self::flatten($posted);
            $properties = EntityTemplate::clean($type, array_map(
                static fn (mixed $v): mixed => is_string($v) ? str_replace(["\r\n", "\r"], "\n", $v) : $v,
                $flat,
            ));
            if ($properties !== []) {
                $clean[self::SCHEMA_PROPERTIES] = self::nest($properties);
            }
            $postedLists = is_array($values[self::SCHEMA_LISTS] ?? null) ? $values[self::SCHEMA_LISTS] : [];
            $lists = [];
            $postedLists = self::isPerType($postedLists) ? (is_array($postedLists[$type->value] ?? null) ? $postedLists[$type->value] : []) : $postedLists;
            foreach (EntityTemplate::cleanLists($type, self::listsInput($postedLists)) as $path => $list) {
                $lists[$path] = ['field' => $list['field'], 'items' => self::nest($list['items'])];
            }
            if ($lists !== []) {
                $clean[self::SCHEMA_LISTS] = $lists;
            }
        }

        return $clean;
    }

    private static function isPerType(array $posted): bool
    {
        foreach (array_keys($posted) as $key) {
            if (is_string($key) && PageType::tryFrom($key) !== null) {
                return true;
            }
        }

        return false;
    }

    public static function listFields(?FieldLayout $layout): array
    {
        $fields = [];
        foreach (FieldPath::all($layout) as $path => [$field, $name]) {
            $columns = [];
            if ($field instanceof Table) {
                foreach ($field->columns as $column) {
                    if (is_string($column['handle'] ?? null) && $column['handle'] !== '') {
                        $columns[$column['handle']] = Text::heading($column) ?: $column['handle'];
                    }
                }
            } elseif ($field instanceof Matrix) {
                foreach ($field->getEntryTypes() as $entryType) {
                    if ($entryType->hasTitleField) {
                        $columns['title'] = \CraftCms\Cms\t('Title');
                    }
                    foreach (FieldPath::all($entryType->getFieldLayout()) as $column => [$subField, $columnName]) {
                        if (MappableFields::kinds($subField) !== []) {
                            $columns[$column] = $columnName;
                        }
                    }
                }
            } else {
                continue;
            }
            if ($columns !== []) {
                $fields[$path] = ['name' => $name, 'columns' => $columns];
            }
        }

        return $fields;
    }

    private static function nest(array $flat): array
    {
        $nested = [];
        foreach ($flat as $path => $value) {
            $node = &$nested;
            foreach (explode('.', $path) as $key) {
                if (!is_array($node)) {
                    continue 2;
                }
                $node[$key] ??= [];
                $node = &$node[$key];
            }
            $node = $value;
            unset($node);
        }

        return $nested;
    }

    private function write(string $path, array $defaults, string $message, ?PageType $defaultType = null): void
    {
        $clean = self::clean($defaults, $defaultType);
        $projectConfig = app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class);

        if ($clean === []) {
            $projectConfig->remove(self::CONFIG_KEY . $path, $message);
            // Removing the last one leaves an empty map (e.g. "categoryGroups: {}"),
            // which Craft would write out as an empty YAML file: remove it
            // too, and its parent when that's left empty (per-site values).
            for ($parent = substr($path, 0, (int)strrpos($path, '.')); $parent !== ''; $parent = substr($parent, 0, (int)strrpos($parent, '.'))) {
                if ($projectConfig->get(self::CONFIG_KEY . $parent) !== []) {
                    break;
                }
                $projectConfig->remove(self::CONFIG_KEY . $parent, $message);
            }
        } else {
            $projectConfig->set(self::CONFIG_KEY . $path, $clean, $message);
        }
    }
}
