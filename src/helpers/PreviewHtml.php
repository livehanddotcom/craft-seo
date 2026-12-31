<?php

namespace livehand\seo\helpers;

use Craft;
use craft\web\View;
use livehand\seo\Plugin;

/** The parts of the SEO field the server renders, refreshed as somebody edits. */
final class PreviewHtml
{
    /**
     * "Why this value?" for each setting, what the checks find, and the
     * structured data, by the name the field's script puts them under.
     *
     * @param array<string, mixed> $preview see Documents::preview()
     * @return array<string, string>
     */
    public static function parts(array $preview): array
    {
        $view = Craft::$app->getView();
        $canEditDefaults = Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_DEFAULTS);

        $parts = [];
        foreach ($preview['trace'] as $key => $entries) {
            $parts[$key] = $view->renderTemplate('livehand-seo/_field/_why', [
                'entries' => $entries,
                'canEditDefaults' => $canEditDefaults,
                'key' => $key,
            ], View::TEMPLATE_MODE_CP);
        }
        $parts['issues'] = $view->renderTemplate('livehand-seo/_field/_issues', [
            'findings' => $preview['findings'],
        ], View::TEMPLATE_MODE_CP);
        if ($preview['schema'] !== null) {
            $parts['schema'] = $view->renderTemplate('livehand-seo/_field/_schema', [
                'schema' => $preview['schema'],
            ], View::TEMPLATE_MODE_CP);
        }

        return $parts;
    }
}
