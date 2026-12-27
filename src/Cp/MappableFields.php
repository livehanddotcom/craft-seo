<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Assets;
use CraftCms\Cms\Field\BaseOptionsField;
use CraftCms\Cms\Field\BaseRelationField;
use CraftCms\Cms\Field\Country;
use CraftCms\Cms\Field\Date;
use CraftCms\Cms\Field\Email;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\Money;
use CraftCms\Cms\Field\Number;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\Table;
use CraftCms\Cms\Field\Markdown;
use CraftCms\Cms\FieldLayout\FieldLayout;
use LiveHand\Seo\Engine\Schema\PropertyKind;
use LiveHand\Seo\Publishing\FieldPath;

/**
 * What the defaults screen's field picker offers for a mapped property:
 * the page's own attributes (title, dates, URL) and its layout's fields,
 * each with the property kinds its token's value suits. Each is picked as
 * its token, `{entry.handle}`, so stored defaults are the same as typed ones.
 */
final class MappableFields
{
    /**
     * @return list<array{token: string, label: string, kinds: list<string>}>
     */
    public static function forLayout(?FieldLayout $layout): array
    {
        $text = PropertyKind::Text->value;
        $date = PropertyKind::Date->value;
        $url = PropertyKind::Url->value;

        $items = [
            self::item('title', \CraftCms\Cms\t('Title'), [$text]),
            self::item('slug', \CraftCms\Cms\t('Slug'), [$text]),
            self::item('url', \CraftCms\Cms\t('URL'), [$url]),
            self::item('postDate', \CraftCms\Cms\t('Post Date'), [$date]),
            self::item('dateCreated', \CraftCms\Cms\t('Date Created'), [$date]),
            self::item('dateUpdated', \CraftCms\Cms\t('Date Updated'), [$date]),
        ];
        foreach (FieldPath::all($layout) as $path => [$field, $name]) {
            $kinds = self::kinds($field);
            if ($kinds !== []) {
                $items[] = self::item($path, $name, $kinds);
            }
        }

        return $items;
    }

    /**
     * The property kinds a field's token suits (see Page::value()). Null is a generated field.
     *
     * @return list<string>
     */
    public static function kinds(?FieldInterface $field): array
    {
        $kind = static fn (PropertyKind ...$kinds): array => array_map(static fn (PropertyKind $k): string => $k->value, $kinds);

        return match (true) {
            $field instanceof PlainText && $field->multiline => $kind(PropertyKind::Text, PropertyKind::Lines, PropertyKind::Steps, PropertyKind::Number, PropertyKind::Duration),
            $field === null, $field instanceof PlainText => $kind(PropertyKind::Text, PropertyKind::Number, PropertyKind::Duration, PropertyKind::Url),
            $field::class === 'CraftCms\\Ckeditor\\Field', $field instanceof Markdown, $field instanceof Email, $field instanceof Country => $kind(PropertyKind::Text),
            $field instanceof Number => $kind(PropertyKind::Number, PropertyKind::Duration, PropertyKind::Text),
            $field instanceof Money => $kind(PropertyKind::Number, PropertyKind::Text),
            $field instanceof Date => $kind(PropertyKind::Date),
            $field instanceof Link, $field instanceof Assets => $kind(PropertyKind::Url),
            $field instanceof BaseRelationField, $field instanceof BaseOptionsField => $kind(PropertyKind::Text),
            $field instanceof Table => $kind(PropertyKind::Lines, PropertyKind::Steps, PropertyKind::Text),
            default => [],
        };
    }

    /**
     * @param list<string> $kinds
     * @return array{token: string, label: string, kinds: list<string>}
     */
    private static function item(string $path, string $label, array $kinds): array
    {
        return ['token' => '{entry.' . $path . '}', 'label' => $label, 'kinds' => $kinds];
    }
}
