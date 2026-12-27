<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Elements\ContentBlock as Block;
use CraftCms\Cms\FieldLayout\FieldLayout;
use LiveHand\Seo\Cp\Text;
use LiveHand\Seo\Engine\Subject\Overrides;
use LiveHand\Seo\Field\SeoField;

/**
 * Where a field is in a page. A Content Block only groups fields, so those in it count like the
 * page's own. The handle of the block comes first in their path: "hero.image".
 */
final class FieldPath
{
    /**
     * Each field and its name, such as "Hero › Image", by path. One of Craft's generated fields
     * is only a text, so there the field is null.
     *
     * @return iterable<string,array{?FieldInterface,string}>
     */
    public static function all(?FieldLayout $layout, string $path = '', string $name = ''): iterable
    {
        foreach ($layout?->getCustomFields() ?? [] as $field) {
            if ($field->handle === null) {
                continue;
            }
            $label = $name.Text::field($field);
            if ($field instanceof ContentBlock) {
                yield from self::all($field->getFieldLayout(), "$path$field->handle.", "$label › ");
            } else {
                yield $path.$field->handle => [$field, $label];
            }
        }
        foreach ($layout?->getGeneratedFields() ?? [] as $field) {
            $handle = $field['handle'] ?? '';
            if ($handle !== '') {
                yield $path.$handle => [null, $name.Text::name(($field['name'] ?? '') ?: $handle)];
            }
        }
    }

    /** @return ?array{ElementInterface,FieldInterface} The element which has the value, and the field */
    public static function find(ElementInterface $owner, string $path): ?array
    {
        [$owner, $handle] = self::owner($owner, $path) ?? [null, ''];
        $field = $owner?->getFieldLayout()?->getFieldByHandle($handle);

        return $field && !$field instanceof ContentBlock ? [$owner, $field] : null;
    }

    /** What Craft worked out for a generated field when it saved the page, as HTML. It keeps "2" as a number. */
    public static function generated(ElementInterface $owner, string $path): string
    {
        [$owner, $handle] = self::owner($owner, $path) ?? [null, ''];

        return (string)($owner?->getGeneratedFieldValues()[$handle] ?? '');
    }

    /** @return ?array{ElementInterface,string} The page, or a block in it, and the handle of the field there */
    private static function owner(ElementInterface $owner, string $path): ?array
    {
        $handles = explode('.', $path);
        $last = array_pop($handles);
        foreach ($handles as $handle) {
            $field = $owner->getFieldLayout()?->getFieldByHandle($handle);
            if (!$field instanceof ContentBlock) {
                return null;
            }
            $owner = self::block($owner, $field);
        }

        return [$owner, $last];
    }

    /** Gives a field a new value. The other fields of its block keep theirs. */
    public static function set(ElementInterface $owner, string $path, mixed $value): void
    {
        $handles = explode('.', $path);
        self::addBlock($owner, array_slice($handles, 0, -1));
        $field = array_shift($handles);
        foreach (array_reverse($handles) as $handle) {
            $value = ['fields' => [$handle => $value]];
        }
        $owner->setFieldValue($field, $value);
    }

    /**
     * Craft copies a new block to every site, with all that's in it. An entry which is older than
     * the block gets an empty one first, so that the value stays on its own site.
     *
     * @param list<string> $handles
     */
    private static function addBlock(ElementInterface $owner, array $handles): void
    {
        foreach ($handles as $handle) {
            $field = $owner->getFieldLayout()?->getFieldByHandle($handle);
            if (!$field instanceof ContentBlock) {
                return;
            }
            $owner = self::block($owner, $field);
            if (!$owner->id) {
                // The entry is saved next, and that gives it a new date.
                $owner->touchOwnersOnSave = false;
                app(Elements::class)->saveElement($owner, false);
                return;
            }
        }
    }

    /**
     * Where the SEO field is. If there are several, the first one counts.
     *
     * @param iterable<FieldInterface>|null $fields
     */
    public static function seo(?iterable $fields): ?string
    {
        foreach ($fields ?? [] as $field) {
            if ($field instanceof SeoField) {
                return (string)$field->handle;
            }
            $inside = $field instanceof ContentBlock ? self::seo($field->getFieldLayout()->getCustomFields()) : null;
            if ($inside !== null) {
                return "$field->handle.$inside";
            }
        }

        return null;
    }

    /** What the SEO field of a page says. Null if it has none. */
    public static function overrides(Entry $entry): ?Overrides
    {
        $path = self::seo($entry->getFieldLayout()?->getCustomFields());
        [$owner, $field] = $path !== null ? self::find($entry, $path) ?? [null, null] : [null, null];

        return $owner && $field instanceof SeoField ? $field->normalizeValue($owner->getFieldValue((string)$field->handle), $owner) : null;
    }

    /** The entry whose field this is, or whose block. */
    public static function entry(?ElementInterface $element): ?Entry
    {
        while ($element instanceof Block) {
            $element = $element->getOwner();
        }

        return $element instanceof Entry ? $element : null;
    }

    /** The element which has the values of a block's fields. */
    public static function block(ElementInterface $owner, ContentBlock $field): Block
    {
        // Craft loads the blocks of several entries at once, but not whose they are. It would look for that each time.
        return $field->normalizeValue($owner->getFieldValue((string)$field->handle), $owner);
    }
}
