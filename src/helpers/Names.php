<?php

namespace livehand\seo\helpers;

use Craft;
use craft\base\FieldInterface;
use craft\fields\BaseOptionsField;
use craft\fields\data\OptionData;

/**
 * What the people who run a site call its fields and their options. Craft
 * lets them translate those names (translations/{language}/site.php), so
 * they're in the language of whoever reads them, or of the page.
 */
final class Names
{
    public static function translate(string $name): string
    {
        return $name !== '' ? Craft::t('site', $name) : '';
    }

    /**
     * A field's name where it's used. If its label is hidden there, Craft
     * calls the field itself "__blank__", but its place in the layout still
     * knows the name.
     */
    public static function field(FieldInterface $field): string
    {
        $label = $field->layoutElement?->label();
        if (is_string($label) && $label !== '') {
            return $label;
        }
        $name = trim((string)$field->name);

        return $name !== '' && $name !== '__blank__' ? self::translate($name) : (string)$field->handle;
    }

    /**
     * The heading of a table's column, or '' if it has none.
     *
     * @param array<array-key, mixed> $column
     */
    public static function heading(array $column): string
    {
        $heading = $column['heading'] ?? '';

        return is_scalar($heading) ? self::translate((string)$heading) : '';
    }

    /**
     * The names of what someone chose. An option which an author typed in
     * has none, so it's shown as it is. One which was removed from the
     * field has none either, and isn't shown.
     *
     * @param iterable<mixed> $options
     * @return list<string>
     */
    public static function options(FieldInterface $field, iterable $options): array
    {
        $isOpen = $field instanceof BaseOptionsField && $field->customOptions;
        $names = [];
        foreach ($options as $option) {
            if (!$option instanceof OptionData || !$option->selected) {
                continue;
            }
            $name = $option->valid ? self::translate((string)$option->label) : ($isOpen ? (string)$option->value : '');
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }
}
