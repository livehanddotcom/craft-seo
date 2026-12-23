<?php

namespace livehand\seo\helpers;

use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\htmlfield\HtmlFieldData;
use Stringable;
use WeakMap;

/**
 * The HTML of a rich text, as a logged-out visitor of its page gets it (see
 * Visitor). The tags, the images and the videos of a page all need it, and
 * it can take a query and a template for each entry in it: made once per value.
 */
final class RichText
{
    /** @var WeakMap<Stringable, string>|null */
    private static ?WeakMap $html = null;

    public static function html(ElementInterface $owner, FieldInterface $field, Stringable $value): string
    {
        if (Visitor::isWithPage($owner->getSite())) {
            // The text keeps its HTML, and the page shows it.
            return (string)$value;
        }
        self::$html ??= new WeakMap();

        return self::$html[$value] ??= Visitor::of($owner->getSite(), static fn(): string => (string)self::ownCopy($owner, $field, $value));
    }

    /**
     * A rich text keeps its HTML once it's asked for. The page itself can use
     * the same one, and show things to people who are logged in.
     */
    private static function ownCopy(ElementInterface $owner, FieldInterface $field, Stringable $value): Stringable
    {
        if (!$value instanceof HtmlFieldData) {
            return $value;
        }
        if (property_exists($field, 'parseEmbeds') && $field->parseEmbeds) {
            // CKEditor would ask each video site for its player, every time. We only need the address.
            $field = clone $field;
            $field->parseEmbeds = false;
        }
        $copy = $field->normalizeValue($value->getRawContent(), $owner);

        return $copy instanceof Stringable ? $copy : $value;
    }
}
