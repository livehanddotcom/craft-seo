<?php

namespace livehand\seo\helpers;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\helpers\ElementHelper;
use craft\helpers\UrlHelper;
use craft\web\View;
use livehand\seo\Feature;
use livehand\seo\Plugin;
use livehand\seo\services\Redirects;
use Throwable;

/**
 * The "Redirects" box in the sidebar of an element's edit screen: which old
 * addresses lead to this page, a link to add one, and a warning when a
 * redirect from the page's own address can never be used.
 */
final class RedirectsSidebar
{
    public static function html(ElementInterface $element): string
    {
        if (!self::applies($element)) {
            return '';
        }
        /** @var Element $element */
        try {
            $canonical = $element->getIsCanonical() ? $element : $element->getCanonical();
            $context = Plugin::getInstance()->getRedirects()->inContext($canonical);
            $siteHandle = $canonical->getSite()->handle;
            $uri = (string)$canonical->uri;

            return Craft::$app->getView()->renderTemplate('livehand-seo/redirects/_sidebar', [
                'total' => $context['total'],
                'rows' => array_map(static fn(array $row): array => [
                    'id' => (int)$row['id'],
                    'source' => '/' . $row['source'],
                    'statusCode' => (int)$row['statusCode'],
                    'automatic' => Redirects::isAutomatic($row),
                    'enabled' => (bool)$row['enabled'],
                    'hitCount' => (int)$row['hitCount'],
                    'allSites' => $row['siteId'] === null,
                ], $context['rows']),
                'shadowed' => $context['shadowed'] !== null ? ['id' => (int)$context['shadowed']['id'], 'source' => '/' . $context['shadowed']['source']] : null,
                'allUrl' => UrlHelper::cpUrl('livehand/seo/redirects', ['element' => $canonical->id, 'forSite' => $siteHandle]),
                'addUrl' => UrlHelper::cpUrl('livehand/seo/redirects/new', [
                    'destination' => $uri === '__home__' ? '/' : $uri,
                    'siteId' => $canonical->siteId,
                    'from' => 'element:' . $canonical->id,
                ]),
                'serving' => Plugin::getInstance()->getSettings()->redirectsEnabled,
            ], View::TEMPLATE_MODE_CP);
        } catch (Throwable $e) {
            // The sidebar is extra; never break the edit screen over it.
            Craft::warning('Couldn’t show redirects in the sidebar: ' . $e->getMessage(), __METHOD__);

            return '';
        }
    }

    private static function applies(ElementInterface $element): bool
    {
        if (!$element instanceof Element || $element->id === null || $element->siteId === null || !$element::hasUris()
            || $element->getIsRevision() || $element->getIsUnpublishedDraft()) {
            return false;
        }
        $canonical = $element->getIsCanonical() ? $element : $element->getCanonical();
        if ($canonical->uri === null || $canonical->uri === '' || ElementHelper::isDraftOrRevision($canonical)) {
            return false;
        }
        $plugin = Plugin::getInstance();

        return $plugin->hasFeature(Feature::Redirects)
            && Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_REDIRECTS);
    }
}
