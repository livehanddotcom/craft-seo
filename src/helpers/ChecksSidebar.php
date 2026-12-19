<?php

namespace livehand\seo\helpers;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\web\View;
use livehand\seo\fields\SeoField;
use livehand\seo\Plugin;
use Throwable;

/**
 * The "SEO checks" box in the sidebar of an element's edit screen: how
 * many things the checks found, the most serious few, and a button to the
 * full list in the SEO field. Where the entry type has no SEO field, the
 * box shows the full list itself. Refreshed after each autosave.
 */
final class ChecksSidebar
{
    /** How many findings the box names when the SEO field has the full list. */
    public const SHOWN = 3;

    public static function html(ElementInterface $element): string
    {
        if (!self::applies($element)) {
            return '';
        }
        /** @var Element $element */
        try {
            $findings = Plugin::getInstance()->getDocuments()->findings($element);
            if ($findings === null) {
                return '';
            }

            return Craft::$app->getView()->renderTemplate('livehand-seo/_sidebar/checks', [
                'summary' => self::summary($element, $findings),
            ], View::TEMPLATE_MODE_CP);
        } catch (Throwable $e) {
            // The sidebar is extra; never break the edit screen over it.
            Craft::warning('Couldn’t show SEO checks in the sidebar: ' . $e->getMessage(), __METHOD__);

            return '';
        }
    }

    /**
     * The box's contents, which the preview refresh replaces.
     *
     * @param list<array<string, mixed>> $findings presented by FindingText
     */
    public static function summary(ElementInterface $element, array $findings): string
    {
        return Craft::$app->getView()->renderTemplate('livehand-seo/_sidebar/_checks-summary', [
            'findings' => $findings,
            'hasField' => self::hasSeoField($element),
            'shown' => self::SHOWN,
        ], View::TEMPLATE_MODE_CP);
    }

    /** Whether the edit screen shows an SEO field (one hidden by a condition doesn't count). */
    public static function hasSeoField(ElementInterface $element): bool
    {
        foreach ($element->getFieldLayout()?->getVisibleCustomFields($element) ?? [] as $field) {
            if ($field instanceof SeoField) {
                return true;
            }
        }

        return false;
    }

    /** Pages only (elements with a URL), and not revisions; drafts are checked as they are. */
    private static function applies(ElementInterface $element): bool
    {
        return $element instanceof Element
            && $element->id !== null
            && $element->siteId !== null
            && $element::hasUris()
            && !$element->getIsRevision()
            && $element->uri !== null && $element->uri !== '';
    }
}
