<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Enums\FileKind;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Assets as AssetsField;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Site\Sites;
use CraftCms\HtmlField\HtmlField;
use CraftCms\HtmlField\HtmlFieldData;
use LiveHand\Seo\Engine\Setup\FieldUse;
use LiveHand\Seo\Engine\Setup\Suggestions;
use LiveHand\Seo\Publishing\FieldPath;

/**
 * How the pages of an entry type use its fields, counted on the site's own content. The setup's
 * suggestions are made from that: a field most pages fill in beats a guess from its name alone.
 */
final class ContentUse
{
    /** How many pages of a type are looked at: the newest. */
    public const SAMPLE = 100;

    /**
     * The fields that fit best as the description and the picture of a type's pages, as the setup
     * and the issue pages offer them: the key and the value in the type's defaults, the field's
     * name, and what speaks for it.
     *
     * @return array<string,array{key: string, value: string, field: string, text: string}> By key
     */
    public static function suggestions(EntryType $entryType): array
    {
        $fields = self::of($entryType);
        $description = Suggestions::description($fields);
        $image = Suggestions::image($fields);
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
     * The fields with text or pictures, in the order of the form. Only counts leave this class,
     * never what an entry says.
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
            $places = array_values(array_filter(array_map(static fn (Entry $page) => FieldPath::find($page, $path), $pages)));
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
            $use->total === 0 => Text::t('“{field}” looks right by its name. There are no pages yet to check it on.', ['field' => $use->name]),
            $use->total >= self::SAMPLE => Text::t('“{field}” is filled in on {filled} of the {total} newest pages.', ['field' => $use->name, 'filled' => $use->filled, 'total' => $use->total]),
            default => Text::t('“{field}” is filled in on {filled} of {total, plural, =1{1 page} other{# pages}}.', ['field' => $use->name, 'filled' => $use->filled, 'total' => $use->total]),
        };
    }

    /** What's in a field. Null for the ones which can't be a description or a picture. */
    public static function kind(?FieldInterface $field): ?string
    {
        return match (true) {
            $field instanceof AssetsField => FieldUse::IMAGE,
            $field instanceof PlainText => FieldUse::TEXT,
            $field instanceof HtmlField => FieldUse::RICH_TEXT, // CKEditor
            default => null,
        };
    }

    /** @return list<Entry> Live pages, on the primary site if it has any */
    private static function newest(EntryType $entryType): array
    {
        $query = Entry::find()->typeId($entryType->id)
            // With a page of its own, so not one at "faq#shipping".
            ->whereNotNull('elements_sites.uri')->where('elements_sites.uri', 'not like', '%#%')
            ->orderByDesc('entries.postDate')->orderByDesc('elements.id')->limit(self::SAMPLE);
        $entries = (clone $query)->siteId(app(Sites::class)->getPrimarySite()->id)->all()
            ?: $query->site('*')->unique()->all();

        return array_values($entries);
    }

    /**
     * How long the text is, without its formatting. 0 if it's empty.
     *
     * @param array{ElementInterface,FieldInterface} $place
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
     * @param list<array{ElementInterface,FieldInterface}> $places
     */
    private static function withPicture(array $places): int
    {
        // A page which is older than its Content Block has no block yet.
        $owners = array_values(array_filter(array_column($places, 0), static fn (ElementInterface $owner): bool => $owner->id !== null));
        if ($owners === []) {
            return 0;
        }
        $handle = (string)$places[0][1]->handle;
        app(Elements::class)->eagerLoadElements($owners[0]::class, $owners, [$handle]);

        return count(array_filter($owners, static fn (ElementInterface $owner): bool => (bool)$owner->getEagerLoadedElements($handle)
            ?->contains(static fn (ElementInterface $asset): bool => $asset instanceof Asset && $asset->kind === FileKind::Image->value)));
    }

    /** @param list<int> $lengths */
    private static function median(array $lengths): ?int
    {
        sort($lengths);

        return $lengths[intdiv(count($lengths), 2)] ?? null;
    }
}
