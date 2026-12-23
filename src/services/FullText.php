<?php

namespace livehand\seo\services;

use Craft;
use craft\base\Element;
use craft\base\FieldInterface;
use craft\elements\Category;
use craft\elements\ContentBlock as Block;
use craft\elements\Entry;
use craft\fields\Addresses;
use craft\fields\ContentBlock;
use craft\fields\Matrix;
use craft\fields\Users;
use craft\helpers\Json;
use craft\models\FieldLayout;
use livehand\seo\fields\SeoField;
use livehand\seo\helpers\Names;
use livehand\seo\sources\PageSource;
use livehand\seo\sources\PageSources;
use yii\base\Component;

/**
 * Which fields pages' full text may be made from: what their Markdown
 * versions and llms-full.txt publish (see Markdown).
 *
 * Both are made from fields, not from what the template shows, so nothing
 * is published until someone chooses it, type by type: a field nobody
 * chose (including one reusing an old name) stays out, and a type of page with
 * none chosen has no full text at all. Blocks (Matrix entry types, Neo
 * block types, Content Block fields) are chosen the same way, as types of
 * their own.
 *
 * Stored in Project Config by type UID, so it deploys with code:
 *
 *   livehandSeo.fullText.{uid}: [field layout element UIDs, and FACTS or CONTENT]
 */
class FullText extends Component
{
    public const CONFIG_KEY = 'livehandSeo.fullText';

    /** What another plugin knows about its page: a product's price and stock, an event's dates. */
    public const FACTS = '@facts';

    /** The page's own text its plugin keeps outside custom fields (Shopify's description). */
    public const CONTENT = '@content';

    /** @var array<string, list<string>>|null choices used in place of the saved ones (see withChoices()) */
    private ?array $draft = null;

    /** @var array<string, list<string>>|null the saved choices, read once: they're asked for with every field written */
    private ?array $saved = null;

    /** @return array<string, list<string>> valid choices, by current handle */
    public function choices(): array
    {
        if ($this->draft !== null) {
            return $this->draft;
        }
        if ($this->saved !== null) {
            return $this->saved;
        }

        // Look up only approved types. In particular don't enumerate sections
        // to find every place a shared entry type or block is used.
        $result = [];
        foreach ($this->stored() as $uid => $ids) {
            $handles = $this->selected($uid);
            if ($handles !== []) {
                $result[$uid] = $handles;
            }
        }

        return $this->saved = $result;
    }

    /** @var array<string, list<string>>|null */
    private ?array $raw = null;
    /** @var array<string, list<string>> */
    private array $byType = [];

    /** @return array<string, list<string>> */
    private function stored(): array
    {
        return $this->raw ??= self::clean(Craft::$app->getProjectConfig()->get(self::CONFIG_KEY));
    }

    /** @return list<string> */
    private function selected(string $uid, ?Element $element = null): array
    {
        if ($this->draft !== null) {
            return $this->draft[$uid] ?? [];
        }
        if (isset($this->byType[$uid])) {
            return $this->byType[$uid];
        }
        $ids = $this->stored()[$uid] ?? [];
        if (!$ids) {
            return [];
        }
        // A page already knows its type. Looking through unrelated groups
        // is only needed when we have just a UID, as in the file's cache key.
        $handles = [];
        if ($element !== null) {
            $layout = match (true) {
                $element instanceof Entry, $element instanceof \benf\neo\elements\Block => $element->getType()->getFieldLayout(),
                $element instanceof Category => $element->getGroup()->getFieldLayout(),
                default => $element->getFieldLayout(),
            };
            if (in_array(self::FACTS, $ids, true) || in_array(self::CONTENT, $ids, true)) {
                $source = PageSources::forElement($element);
                if ($source) {
                    $handles = array_values(array_intersect(array_column($this->sourceFields($source), 'handle'), $ids));
                }
            }
        } else {
            $layout = Craft::$app->getEntries()->getEntryTypeByUid($uid)?->getFieldLayout()
                ?? Craft::$app->getCategories()->getGroupByUid($uid)?->getFieldLayout();
        }
        if (!$element && !$layout) {
            $field = Craft::$app->getFields()->getFieldByUid($uid);
            $layout = $field instanceof ContentBlock ? $field->getFieldLayout() : null;
        }
        if (!$element && !$layout) {
            foreach (PageSources::active() as $source) {
                $group = $source->groupByUid($uid);
                if ($group !== null) {
                    $layout = $source->fieldLayout($group);
                    $handles = array_values(array_intersect(array_column($this->sourceFields($source), 'handle'), $ids));
                    break;
                }
            }
        }
        if (!$element && !$layout && Craft::$app->getPlugins()->isPluginEnabled('neo')) {
            foreach (\benf\neo\Plugin::$plugin->blockTypes->getAllBlockTypes() as $block) {
                if ($block->uid === $uid) {
                    $layout = $block->getFieldLayout();
                    break;
                }
            }
        }
        foreach ($layout?->getCustomFields() ?? [] as $field) {
            if (self::hasText($field) && in_array($field->layoutElement->uid ?? null, $ids, true)) {
                $handles[] = (string)$field->handle;
            }
        }

        return $this->byType[$uid] = $handles;
    }

    /** Reads the saved choices again after a layout or config change. */
    public function forget(): void
    {
        $this->saved = $this->raw = null;
        $this->byType = [];
    }

    public function allows(Element $element, string $handle): bool
    {
        return in_array($handle, $this->selected(self::typeUid($element), $element), true);
    }

    public function covers(Element $element): bool
    {
        return $this->selected(self::typeUid($element), $element) !== [];
    }

    /** A form opened before a layout change can only approve the original instances. */
    public function submitted(array $fields): array
    {
        $choices = [];
        foreach ($this->types() as $uid => $type) {
            foreach ($type['fields'] as $field) {
                if (($fields[$uid][$field['id']] ?? null) === $field['handle']) {
                    $choices[$uid][] = $field['handle'];
                }
            }
        }

        return $choices;
    }

    /**
     * Saves the choices. Types and fields that don't exist are dropped.
     *
     * @param array<array-key, mixed> $choices
     */
    public function save(array $choices): void
    {
        $choices = $this->known(self::clean($choices), true);
        $projectConfig = Craft::$app->getProjectConfig();
        if ($choices !== []) {
            $projectConfig->set(self::CONFIG_KEY, $choices, 'Update the fields published as full text');
        } elseif ($projectConfig->get(self::CONFIG_KEY) !== null) {
            $projectConfig->remove(self::CONFIG_KEY, 'Update the fields published as full text');
        }
        $this->forget();
    }

    /**
     * Runs $work as if these were the saved choices, for the preview.
     *
     * @template T
     * @param array<array-key, mixed> $choices
     * @param callable(): T $work
     * @return T
     */
    public function withChoices(array $choices, callable $work): mixed
    {
        $before = $this->draft;
        $this->draft = $this->known(self::clean($choices));
        try {
            return $work();
        } finally {
            $this->draft = $before;
        }
    }

    /**
     * The choices by handle, for the settings export: UIDs differ between
     * projects.
     *
     * @return array<string, list<string>>
     */
    public function toHandles(): array
    {
        $byHandle = [];
        foreach ($this->types() as $uid => $type) {
            if (isset($this->choices()[$uid])) {
                $byHandle[$type['key']] = $this->choices()[$uid];
            }
        }
        ksort($byHandle);

        return $byHandle;
    }

    /**
     * Choices from an export, by this project's UIDs.
     *
     * @param array<array-key, mixed> $byHandle see toHandles()
     * @return array{0: array<string, list<string>>, 1: list<string>} the choices, and the types and fields that aren't here
     */
    public function fromHandles(array $byHandle): array
    {
        $choices = [];
        $missing = [];
        $types = array_column($this->types(), null, 'key');
        foreach (self::clean($byHandle) as $key => $handles) {
            $type = $types[$key] ?? null;
            if ($type === null) {
                $missing[] = $key;
                continue;
            }
            $known = array_column($type['fields'], 'handle');
            $choices[$type['uid']] = array_values(array_intersect($handles, $known));
            foreach (array_diff($handles, $known) as $handle) {
                $missing[] = "{$key}.{$handle}";
            }
        }

        return [$choices, $missing];
    }

    /** Changes with the choices: cached text made from others is never served. */
    public function version(): string
    {
        return substr(hash('sha256', Json::encode([$this->choices(), $this->stored()])), 0, 16);
    }

    /**
     * Every type that can be chosen for: types of pages first, then the
     * blocks their fields hold, each with its fields in the layout's order.
     *
     * @return array<string, array{uid: string, key: string, name: string, kind: string, usedIn: list<string>, isBlock: bool, fields: list<array{id: string, handle: string, name: string, type: string, chosen: bool}>}>
     */
    public function types(): array
    {
        $types = [];
        $blocks = [];
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            if (array_filter($section->getSiteSettings(), static fn($settings): bool => (bool)$settings->hasUrls) === []) {
                continue;
            }
            foreach ($section->getEntryTypes() as $entryType) {
                $uid = (string)$entryType->uid;
                $types[$uid] ??= $this->type($uid, "entryTypes:{$entryType->handle}", $entryType->name, Craft::t('livehand-seo', 'Entry type'), $entryType->getFieldLayout(), [], $blocks);
                $types[$uid]['usedIn'][] = (string)$section->name;
            }
        }
        foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
            if (array_filter($group->getSiteSettings(), static fn($settings): bool => (bool)$settings->hasUrls) !== []) {
                $types[(string)$group->uid] = $this->type((string)$group->uid, "categoryGroups:{$group->handle}", (string)$group->name, Craft::t('livehand-seo', 'Category group'), $group->getFieldLayout(), [], $blocks);
            }
        }
        foreach (PageSources::active() as $source) {
            foreach ($source->groups() as $group) {
                $types[$group->uid] = $this->type($group->uid, "{$source->configKey()}:{$group->handle}", $group->name, Craft::t('livehand-seo', $source->groupLabel()), $source->fieldLayout($group), $this->sourceFields($source), $blocks);
            }
        }
        $types = array_filter($types, static fn(array $type): bool => $type['fields'] !== []);
        uasort($types, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        // Blocks, and the blocks inside those. A type used for both pages and blocks is listed once.
        $blockTypes = [];
        while ($blocks !== []) {
            $uid = (string)array_key_first($blocks);
            $block = $blocks[$uid];
            unset($blocks[$uid]);
            if (isset($types[$uid]) || isset($blockTypes[$uid])) {
                continue;
            }
            $found = [];
            $blockTypes[$uid] = ['isBlock' => true] + $this->type($uid, $block['key'], $block['name'], $block['kind'], $block['layout'], [], $found);
            $blockTypes[$uid]['usedIn'] = [$block['in']];
            $blocks += $found;
        }
        $blockTypes = array_filter($blockTypes, static fn(array $type): bool => $type['fields'] !== []);
        uasort($blockTypes, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return $types + $blockTypes;
    }

    /**
     * @param string $key its handle, with what it is: the same in other projects (see toHandles())
     * @param list<array{handle: string, name: string, type: string}> $extra fields that aren't in the layout
     * @param array<string, array{key: string, name: string, kind: string, layout: ?FieldLayout, in: string}> $blocks the types its blocks have are added
     * @return array{uid: string, key: string, name: string, kind: string, usedIn: list<string>, isBlock: bool, fields: list<array{id: string, handle: string, name: string, type: string, chosen: bool}>}
     */
    private function type(string $uid, string $key, string $name, string $kind, ?FieldLayout $layout, array $extra, array &$blocks): array
    {
        $fields = array_map(static fn(array $item): array => $item + ['id' => $item['handle']], $extra);
        foreach ($layout?->getCustomFields() ?? [] as $field) {
            if (!self::hasText($field) || empty($field->layoutElement->uid)) {
                continue;
            }
            $fieldName = Names::field($field);
            $fields[] = ['id' => $field->layoutElement->uid, 'handle' => (string)$field->handle, 'name' => $fieldName, 'type' => $field::displayName()];
            if ($field instanceof Matrix) {
                foreach ($field->getEntryTypes() as $entryType) {
                    $blocks[(string)$entryType->uid] ??= ['key' => "entryTypes:{$entryType->handle}", 'name' => (string)$entryType->name, 'kind' => Craft::t('livehand-seo', 'Block'), 'layout' => $entryType->getFieldLayout(), 'in' => $fieldName];
                }
            } elseif ($field instanceof \benf\neo\Field) {
                foreach ($field->getBlockTypes() as $blockType) {
                    $blocks[(string)$blockType->uid] ??= ['key' => "neo:{$field->handle}/{$blockType->handle}", 'name' => (string)$blockType->name, 'kind' => Craft::t('livehand-seo', 'Block'), 'layout' => $blockType->getFieldLayout(), 'in' => $fieldName];
                }
            } elseif ($field instanceof ContentBlock) {
                // A layout can give the field another handle, but the choices are the same everywhere.
                $blocks[(string)$field->uid] ??= ['key' => 'contentBlocks:' . $field->layoutElement->getOriginalHandle(), 'name' => $fieldName, 'kind' => ContentBlock::displayName(), 'layout' => $field->getFieldLayout(), 'in' => $name];
            }
        }
        $chosen = $this->choices()[$uid] ?? [];

        return [
            'uid' => $uid,
            'key' => $key,
            'name' => $name,
            'kind' => $kind,
            'usedIn' => [],
            'isBlock' => false,
            'fields' => array_map(static fn(array $field): array => $field + ['chosen' => in_array($field['handle'], $chosen, true)], $fields),
        ];
    }

    /** @return list<array{handle: string, name: string, type: string}> */
    private function sourceFields(PageSource $source): array
    {
        $fields = [];
        if ($source->factsLabel() !== null) {
            $fields[] = ['handle' => self::FACTS, 'name' => $source->factsLabel(), 'type' => ''];
        }
        if ($source->contentLabel() !== null) {
            $fields[] = ['handle' => self::CONTENT, 'name' => $source->contentLabel(), 'type' => ''];
        }

        return $fields;
    }

    /** Whether a field is ever written: people, addresses and the SEO field never are. */
    private static function hasText(FieldInterface $field): bool
    {
        return !$field instanceof SeoField && !$field instanceof Users && !$field instanceof Addresses;
    }

    /** What an element's fields are chosen by: its entry type, category group, block type, Content Block field or other plugin's group. */
    public static function typeUid(Element $element): string
    {
        return (string)match (true) {
            $element instanceof Entry => $element->getType()->uid,
            $element instanceof Category => $element->getGroup()->uid,
            $element instanceof \benf\neo\elements\Block => $element->getType()->uid,
            $element instanceof Block => $element->getField()?->uid,
            default => PageSources::groupOf($element)?->uid,
        };
    }

    /**
     * Without types and fields that don't exist (any more).
     *
     * @param array<string, list<string>> $choices
     * @return array<string, list<string>>
     */
    private function known(array $choices, bool $storeIds = false): array
    {
        $known = [];
        foreach ($this->types() as $uid => $type) {
            // In the layout's order, so the same choice is always stored the same.
            $matching = array_filter($type['fields'], static fn(array $field): bool => in_array($field['handle'], $choices[$uid] ?? [], true));
            $handles = array_column($matching, $storeIds ? 'id' : 'handle');
            if ($handles !== []) {
                $known[$uid] = $handles;
            }
        }
        ksort($known);

        return $known;
    }

    /** @return array<string, list<string>> */
    private static function clean(mixed $value): array
    {
        $choices = [];
        foreach (is_array($value) ? $value : [] as $uid => $handles) {
            $handles = array_values(array_unique(array_filter(is_array($handles) ? $handles : [], static fn(mixed $h): bool => is_string($h) && $h !== '')));
            if ($handles !== []) {
                $choices[(string)$uid] = $handles;
            }
        }

        return $choices;
    }
}
