<?php

namespace livehand\seo\controllers;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\web\Controller;
use craft\web\View;
use livehand\seo\helpers\ChecksSidebar;
use livehand\seo\Plugin;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Fresh SEO field preview data for an element (usually the draft being
 * edited). The field calls this after each autosave, so defaults that
 * depend on other fields, like "{entry.title} – {site.name}", follow edits.
 * The sidebar's SEO checks box takes its part ("sidebar") from the same
 * response, or calls it itself when the page has no SEO field.
 */
class PreviewController extends Controller
{
    /**
     * GET livehand-seo/preview/data?elementType=…&elementId=…&siteId=…[&draftId=…]
     */
    public function actionData(): Response
    {
        $this->requireCpRequest();

        $elementType = $this->request->getRequiredQueryParam('elementType');
        $siteId = (int)$this->request->getRequiredQueryParam('siteId');
        $elementId = (int)$this->request->getQueryParam('elementId');
        $draftId = (int)$this->request->getQueryParam('draftId');

        if (!is_string($elementType) || !is_subclass_of($elementType, ElementInterface::class) || !(new \ReflectionClass($elementType))->isInstantiable()) {
            throw new BadRequestHttpException('Invalid element type');
        }

        $query = $elementType::find()->siteId($siteId)->status(null);
        if ($draftId > 0) {
            // Includes provisional drafts: the unsaved changes Craft autosaves.
            $query->draftId($draftId)->provisionalDrafts(null);
        } elseif ($elementId > 0) {
            $query->id($elementId);
        } else {
            throw new BadRequestHttpException('elementId or draftId is required');
        }

        $element = $query->one();
        if (!$element instanceof Element) {
            throw new NotFoundHttpException('Element not found');
        }
        if (!Craft::$app->getElements()->canView($element)) {
            throw new ForbiddenHttpException('You can’t view this element.');
        }

        $preview = Plugin::getInstance()->getDocuments()->preview($element);
        $canEditDefaults = Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_DEFAULTS);

        $why = [];
        foreach ($preview['trace'] as $key => $entries) {
            $why[$key] = $this->getView()->renderTemplate('livehand-seo/_field/_why', [
                'entries' => $entries,
                'canEditDefaults' => $canEditDefaults,
                'key' => $key,
            ], View::TEMPLATE_MODE_CP);
        }

        $why['issues'] = $this->getView()->renderTemplate('livehand-seo/_field/_issues', [
            'findings' => $preview['findings'],
        ], View::TEMPLATE_MODE_CP);

        if ($preview['findings'] !== null) {
            $why['sidebar'] = ChecksSidebar::summary($element, $preview['findings']);
        }

        if ($preview['schema'] !== null) {
            $why['schema'] = $this->getView()->renderTemplate('livehand-seo/_field/_schema', [
                'schema' => $preview['schema'],
            ], View::TEMPLATE_MODE_CP);
        }

        return $this->asJson(['preview' => $preview, 'why' => $why]);
    }
}
