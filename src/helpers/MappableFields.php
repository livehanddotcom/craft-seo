<?php

namespace livehand\seo\helpers;

use Craft;
use craft\base\FieldInterface;
use craft\fields\Assets;
use craft\fields\BaseOptionsField;
use craft\fields\BaseRelationField;
use craft\fields\Country;
use craft\fields\Date;
use craft\fields\Email;
use craft\fields\Link;
use craft\fields\Money;
use craft\fields\Number;
use craft\fields\PlainText;
use craft\fields\Table;
use craft\htmlfield\HtmlField;
use craft\models\FieldLayout;
use livehand\seo\engine\Schema\PropertyKind;
use livehand\seo\sources\PageSource;

/**
 * What the defaults screen's field picker offers for a mapped property:
 * the page's own attributes (title, dates, URL), its source's (Calendar:
 * when the event starts) and its layout's fields, each with the property
 * kinds its token's value suits. Each is picked as its token,
 * `{entry.handle}`, so stored defaults are the same as typed ones.
 */
final class MappableFields
{
    /**
     * @return list<array{token: string, label: string, kinds: list<string>}>
     */
    public static function forLayout(?FieldLayout $layout, string $targetType, ?PageSource $source = null): array
    {
        $text = PropertyKind::Text->value;
        $date = PropertyKind::Date->value;
        $url = PropertyKind::Url->value;

        $items = [
            self::item('title', Craft::t('app', 'Title'), [$text]),
            self::item('slug', Craft::t('app', 'Slug'), [$text]),
            self::item('url', Craft::t('app', 'URL'), [$url]),
        ];
        if ($targetType !== 'categoryGroup') {
            $items[] = self::item('postDate', Craft::t('app', 'Post Date'), [$date]);
        }
        $items[] = self::item('dateCreated', Craft::t('app', 'Date Created'), [$date]);
        $items[] = self::item('dateUpdated', Craft::t('app', 'Date Updated'), [$date]);
        foreach ($source?->mappableAttributes() ?? [] as $handle => [$label, $kinds]) {
            $items[] = self::item($handle, $label, $kinds);
        }
        foreach ($layout?->getCustomFields() ?? [] as $field) {
            $kinds = self::kinds($field);
            if ($kinds !== [] && $field->handle !== null) {
                $items[] = self::item($field->handle, Craft::t('site', (string)($field->name ?? $field->handle)), $kinds);
            }
        }

        return $items;
    }

    /**
     * The property kinds a field's token suits (see ElementSubject::value()).
     *
     * @return list<string>
     */
    public static function kinds(FieldInterface $field): array
    {
        $kind = static fn (PropertyKind ...$kinds): array => array_map(static fn (PropertyKind $k): string => $k->value, $kinds);

        return match (true) {
            $field instanceof PlainText => $field->multiline
                ? $kind(PropertyKind::Text, PropertyKind::Lines, PropertyKind::Steps, PropertyKind::Number, PropertyKind::Duration)
                : $kind(PropertyKind::Text, PropertyKind::Number, PropertyKind::Duration, PropertyKind::Url),
            $field instanceof HtmlField, $field instanceof Email, $field instanceof Country => $kind(PropertyKind::Text),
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
    private static function item(string $handle, string $label, array $kinds): array
    {
        return ['token' => '{entry.' . $handle . '}', 'label' => $label, 'kinds' => $kinds];
    }
}
