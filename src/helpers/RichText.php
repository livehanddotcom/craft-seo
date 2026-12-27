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
    /** Elements whose content isn't there to be read as text. The full text for AI tools leaves them out as well. */
    private const NOT_TEXT = '~<(script|style|noscript|template|svg|math|iframe|object|video|audio|canvas|form|button|select|textarea)(?![\w-])[^>]*(?<!/)>.*?</\1\s*>~is';

    /** Opening/closing tags of block elements, plus <br> and <hr>. */
    private const BLOCK_BOUNDARY = '~</?(?:address|article|aside|blockquote|br|dd|div|dl|dt|figcaption|figure|footer|h[1-6]|header|hr|li|main|nav|ol|p|pre|section|table|td|th|tr|ul)\b[^>]*>~i';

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

    /** The words people read, on one line. */
    public static function text(string $html): string
    {
        // strip_tags alone would keep the code of a script, and glue
        // "<p>One.</p><p>Two</p>" into "One.Two".
        $html = preg_replace(self::NOT_TEXT, ' ', $html) ?? $html;
        $text = strip_tags((string)preg_replace(self::BLOCK_BOUNDARY, ' $0', $html));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string)preg_replace('/\s+/u', ' ', $text));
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
