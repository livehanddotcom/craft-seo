<?php

namespace livehand\seo\helpers;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\base\NestedElementInterface;
use craft\elements\ContentBlock as Block;
use craft\fields\ContentBlock;
use craft\models\FieldLayout;
use livehand\seo\engine\Subject\Overrides;
use livehand\seo\fields\SeoField;

/**
 * Where a field is in a page. A Content Block (since Craft 5.8) only
 * groups fields, so those in it count like the page's own. The handle of
 * the block comes first in their path: "hero.image".
 */
final class FieldPath
{
    /**
     * The fields of a layout by path, each with its name, such as
     * "Hero › Image".
     *
     * @return iterable<string, array{FieldInterface, string}>
     */
    public static function all(?FieldLayout $layout, string $path = '', string $name = ''): iterable
    {
        foreach ($layout?->getCustomFields() ?? [] as $field) {
            if ($field->handle === null) {
                continue;
            }
            $label = $name . Names::field($field);
            if ($field instanceof ContentBlock) {
                yield from self::all($field->getFieldLayout(), "{$path}{$field->handle}.", "{$label} › ");
            } else {
                yield $path . $field->handle => [$field, $label];
            }
        }
    }

    /**
     * The fields with content that authors see for an element, each with the
     * element which has its value: its own, and those in its Content Blocks.
     *
     * @return iterable<array{ElementInterface, FieldInterface}>
     */
    public static function visible(ElementInterface $owner): iterable
    {
        foreach ($owner->getFieldLayout()?->getVisibleCustomFields($owner) ?? [] as $field) {
            if ($field instanceof ContentBlock) {
                yield from self::visible(self::block($owner, $field));
            } elseif (!$field instanceof SeoField) {
                yield [$owner, $field];
            }
        }
    }

    /** @return array{ElementInterface, FieldInterface}|null the element which has the value (the page, or a block in it), and the field */
    public static function find(ElementInterface $owner, string $path): ?array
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
        $field = $owner->getFieldLayout()?->getFieldByHandle($last);

        return $field !== null && !$field instanceof ContentBlock ? [$owner, $field] : null;
    }

    /** The element which has the values of a block's fields. */
    public static function block(ElementInterface $owner, ContentBlock $field): Block
    {
        /** @var Block $block */
        $block = $owner->getFieldValue((string)$field->handle);
        // Craft loads the blocks of several pages at once, but doesn't say whose they are.
        $block->setOwner($owner);

        return $block;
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
     * Craft copies a new block to every site, with all that's in it. A page
     * which is older than the block gets an empty one first, so the value
     * stays on its own site.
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
            if ($owner->id === null) {
                if (property_exists($owner, 'touchOwnersOnSave')) {
                    // The page is saved next, and that gives it a new date.
                    $owner->touchOwnersOnSave = false;
                }
                Craft::$app->getElements()->saveElement($owner, false);

                return;
            }
        }
    }

    /**
     * The path of the SEO field, or null if there's none. With several, the
     * first one counts.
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
                return "{$field->handle}.{$inside}";
            }
        }

        return null;
    }

    /** What a page's SEO field says, or null if it has none. */
    public static function overrides(ElementInterface $element): ?Overrides
    {
        $path = self::seo($element->getFieldLayout()?->getCustomFields());
        [$owner, $field] = $path !== null ? self::find($element, $path) ?? [null, null] : [null, null];
        if ($owner === null || $field === null) {
            return null;
        }
        $value = $owner->getFieldValue((string)$field->handle);

        return $value instanceof Overrides ? $value : new Overrides();
    }

    /** The page whose field this is, or whose block. */
    public static function page(?ElementInterface $element): ?Element
    {
        while ($element instanceof Block && $element instanceof NestedElementInterface) {
            $element = $element->getOwner();
        }

        return $element instanceof Element ? $element : null;
    }
}
