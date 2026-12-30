<?php

namespace livehand\seo\helpers;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\fields\Assets as AssetsField;
use craft\fields\PlainText;
use craft\htmlfield\HtmlField;
use craft\htmlfield\HtmlFieldData;
use craft\models\EntryType;
use livehand\seo\engine\Setup\FieldUse;
use livehand\seo\engine\Setup\Suggestions;

/**
 * How the pages of an entry type use its fields, counted on the site's own
 * content. The setup's suggestions are made from that: a field most pages
 * fill in beats a guess from its name alone.
 */
final class ContentUse
{
    /** How many pages of a type are looked at: the newest. */
    public const SAMPLE = 100;

    /**
     * The fields that fit best as the description and the picture of a
     * type's pages, null where none does.
     *
     * @return array{description: FieldUse|null, image: FieldUse|null}
     */
    public static function suggest(EntryType $entryType): array
    {
        $fields = self::of($entryType);

        return ['description' => Suggestions::description($fields), 'image' => Suggestions::image($fields)];
    }

    /**
     * The same as the setup and the issue pages offer them: the key and the
     * value in the type's defaults, the field's name, and what speaks for it.
     *
     * @return array<string, array{key: string, value: string, field: string, text: string}> by key
     */
    public static function suggestions(EntryType $entryType): array
    {
        ['description' => $description, 'image' => $image] = self::suggest($entryType);
        $suggestions = [];
        if ($description !== null) {
            $suggestions['description'] = ['key' => 'description', 'value' => Suggestions::template($description), 'field' => $description->name, 'text' => self::describe($description)];
        }
        if ($image !== null) {
            $suggestions['ogImageField'] = ['key' => 'ogImageField', 'value' => $image->path, 'field' => $image->name, 'text' => self::describe($image)];
        }

        return $suggestions;
    }

    /**
     * The fields with text or pictures, in the order of the form. Only
     * counts leave this class, never what an entry says.
     *
     * @return list<FieldUse>
     */
    public static function of(EntryType $entryType): array
    {
        $fields = [];
        foreach (FieldPath::all($entryType->getFieldLayout()) as $path => [$field, $name]) {
            $kind = self::kind($field);
            if ($kind !== null) {
                $fields[$path] = [$name, $kind];
            }
        }
        if ($fields === []) {
            return [];
        }

        $pages = self::newest($entryType);
        $uses = [];
        foreach ($fields as $path => [$name, $kind]) {
            // Each page's own field, or the one in its Content Block.
            $places = array_values(array_filter(array_map(static fn(Entry $page): ?array => FieldPath::find($page, $path), $pages)));
            $lengths = $kind === FieldUse::IMAGE ? [] : array_values(array_filter(array_map(self::length(...), $places)));
            $uses[] = new FieldUse(
                path: $path,
                name: $name,
                kind: $kind,
                filled: $kind === FieldUse::IMAGE ? self::withPicture($places) : count($lengths),
                total: count($pages),
                length: self::median($lengths),
            );
        }

        return $uses;
    }

    /** "“Summary” is filled in on 26 of 30 pages." */
    public static function describe(FieldUse $use): string
    {
        return match (true) {
            $use->total === 0 => Craft::t('livehand-seo', '“{field}” looks right by its name. There are no pages yet to check it on.', ['field' => $use->name]),
            $use->total >= self::SAMPLE => Craft::t('livehand-seo', '“{field}” is filled in on {filled} of the {total} newest pages.', ['field' => $use->name, 'filled' => $use->filled, 'total' => $use->total]),
            default => Craft::t('livehand-seo', '“{field}” is filled in on {filled} of {total, plural, =1{1 page} other{# pages}}.', ['field' => $use->name, 'filled' => $use->filled, 'total' => $use->total]),
        };
    }

    public static function kind(FieldInterface $field): ?string
    {
        return match (true) {
            $field instanceof AssetsField => FieldUse::IMAGE,
            $field instanceof PlainText => FieldUse::TEXT,
            $field instanceof HtmlField => FieldUse::RICH_TEXT, // CKEditor, Redactor
            default => null,
        };
    }

    /** @return list<Entry> live pages, on the primary site if it has any */
    private static function newest(EntryType $entryType): array
    {
        $query = Entry::find()
            ->typeId($entryType->id)
            ->uri(ElementUrls::PAGES)
            ->orderBy(['entries.postDate' => SORT_DESC, 'elements.id' => SORT_DESC])
            ->limit(self::SAMPLE);
        /** @var list<Entry> $entries */
        $entries = (clone $query)->siteId(Craft::$app->getSites()->getPrimarySite()->id)->all()
            ?: $query->site('*')->unique()->all();

        return $entries;
    }

    /**
     * How long the text is, without its formatting; 0 when it's empty.
     *
     * @param array{ElementInterface, FieldInterface} $place
     */
    private static function length(array $place): int
    {
        [$owner, $field] = $place;
        $value = $owner->getFieldValue((string)$field->handle);
        // As it's stored: showing it could render the entries inside it.
        $text = $value instanceof HtmlFieldData ? $value->getRawContent() : (is_scalar($value) ? (string)$value : '');

        return mb_strlen(trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5)));
    }

    /**
     * How many of them have a picture, asked in one query.
     *
     * @param list<array{ElementInterface, FieldInterface}> $places
     */
    private static function withPicture(array $places): int
    {
        // A page that's older than its Content Block has no block yet.
        $owners = array_values(array_filter(array_column($places, 0), static fn(ElementInterface $owner): bool => $owner->id !== null));
        if ($owners === []) {
            return 0;
        }
        $handle = (string)$places[0][1]->handle;
        Craft::$app->getElements()->eagerLoadElements($owners[0]::class, $owners, [$handle]);

        return count(array_filter($owners, static function(ElementInterface $owner) use ($handle): bool {
            foreach ($owner->getEagerLoadedElements($handle) ?? [] as $asset) {
                if ($asset instanceof Asset && $asset->kind === Asset::KIND_IMAGE) {
                    return true;
                }
            }

            return false;
        }));
    }

    /** @param list<int> $lengths */
    private static function median(array $lengths): ?int
    {
        sort($lengths);

        return $lengths[intdiv(count($lengths), 2)] ?? null;
    }
}
