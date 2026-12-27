<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use LiveHand\Seo\Publishing\Markdown;

final class FullText
{
    public const CONFIG_KEY = 'livehandSeo.fullText';

    public function submitted(array $fields): array
    {
        $types = $this->types();
        // The form has no controls for layouts supplied by missing plugins.
        $choices = array_diff_key((array)app(ProjectConfig::class)->get(self::CONFIG_KEY), $types);
        foreach ($types as $uid => $type) {
            foreach ($type['fields'] as $field) {
                if (($fields[$uid][$field['id']] ?? null) === $field['handle']) {
                    $choices[$uid][] = $field['id'];
                }
            }
        }

        return $choices;
    }

    public function save(array $choices): void
    {
        $projectConfig = app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class);
        if ($choices !== []) {
            $projectConfig->set(self::CONFIG_KEY, $choices, 'Update the fields published as full text');
        } elseif ($projectConfig->get(self::CONFIG_KEY) !== null) {
            $projectConfig->remove(self::CONFIG_KEY, 'Update the fields published as full text');
        }
    }

    public function types(): array
    {
        $types = [];
        $blocks = [];
        foreach (app(\CraftCms\Cms\Section\Sections::class)->getAllSections() as $section) {
            if (array_filter($section->getSiteSettings(), static fn($settings): bool => (bool)$settings->hasUrls) === []) {
                continue;
            }
            foreach ($section->getEntryTypes() as $entryType) {
                $uid = (string)$entryType->uid;
                $types[$uid] ??= $this->type($uid, "entryTypes:{$entryType->handle}", Text::name($entryType->name), Text::t('Entry type'), $entryType->getFieldLayout(), $blocks);
                $types[$uid]['usedIn'][] = Text::name($section->name);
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
            $blockTypes[$uid] = ['isBlock' => true] + $this->type($uid, $block['key'], $block['name'], $block['kind'], $block['layout'], $found);
            $blockTypes[$uid]['usedIn'] = [$block['in']];
            $blocks += $found;
        }
        $blockTypes = array_filter($blockTypes, static fn(array $type): bool => $type['fields'] !== []);
        uasort($blockTypes, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return $types + $blockTypes;
    }

    private function type(string $uid, string $key, string $name, string $kind, ?FieldLayout $layout, array &$blocks): array
    {
        $fields = [];
        foreach ($layout?->getCustomFields() ?? [] as $field) {
            if (!Markdown::hasText($field) || empty($field->layoutElement->uid)) {
                continue;
            }
            $fields[] = ['id' => $field->layoutElement->uid, 'handle' => (string)$field->handle, 'name' => Text::field($field), 'type' => $field::displayName()];
            if ($field instanceof Matrix) {
                foreach ($field->getEntryTypes() as $entryType) {
                    $blocks[(string)$entryType->uid] ??= ['key' => "entryTypes:{$entryType->handle}", 'name' => Text::name($entryType->name), 'kind' => Text::t('Block'), 'layout' => $entryType->getFieldLayout(), 'in' => Text::field($field)];
                }
            } elseif ($field instanceof ContentBlock) {
                // A layout can give the field another handle, but the choices are the same everywhere.
                $blocks[(string)$field->uid] ??= ['key' => 'contentBlocks:'.$field->layoutElement->getOriginalHandle(), 'name' => Text::field($field), 'kind' => ContentBlock::displayName(), 'layout' => $field->getFieldLayout(), 'in' => $name];
            }
        }
        $chosen = (array)app(ProjectConfig::class)->get(self::CONFIG_KEY.'.'.$uid);

        return [
            'uid' => $uid,
            'key' => $key,
            'name' => $name,
            'kind' => $kind,
            'usedIn' => [],
            'isBlock' => false,
            'fields' => array_map(static fn(array $field): array => $field + ['chosen' => in_array($field['id'], $chosen, true)], $fields),
        ];
    }

    /** Handles are portable. The stored choices are layout element UIDs. */
    public function choices(): array
    {
        $choices = [];
        foreach ($this->types() as $uid => $type) {
            foreach ($type['fields'] as $field) {
                if ($field['chosen']) {
                    $choices[$uid][] = $field['handle'];
                }
            }
        }
        return $choices;
    }

    public function saveHandles(array $choices): void
    {
        $stored = (array)app(ProjectConfig::class)->get(self::CONFIG_KEY);
        foreach ($this->types() as $uid => $type) {
            if (isset($choices[$uid])) {
                $stored[$uid] = array_column(array_filter($type['fields'], static fn ($field) =>
                    in_array($field['handle'], $choices[$uid], true)), 'id');
                if (!$stored[$uid]) {
                    unset($stored[$uid]);
                }
            }
        }
        $this->save($stored);
    }

    public function toHandles(): array
    {
        $byHandle = [];
        $chosen = $this->choices();
        foreach ($this->types() as $uid => $type) {
            if (isset($chosen[$uid])) {
                $byHandle[$type['key']] = $chosen[$uid];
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
            if (!$type && str_starts_with($key, 'categoryGroups:')) {
                $converted = SettingsTransfer::convertedType(substr($key, strlen('categoryGroups:')));
                $type = $converted ? ($types['entryTypes:'.$converted->handle] ?? null) : null;
            }
            if ($type === null) {
                $missing[] = $key;
                continue;
            }
            $known = array_column($type['fields'], 'handle');
            // Compare the selected fields in layout order, just as saveHandles stores them.
            $choices[$type['uid']] = array_values(array_intersect($known, $handles));
            foreach (array_diff($handles, $known) as $handle) {
                $missing[] = "{$key}.{$handle}";
            }
        }

        return [$choices, $missing];
    }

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
