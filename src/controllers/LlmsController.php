<?php

namespace livehand\seo\controllers;

use Craft;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\web\Controller;
use livehand\seo\engine\Llms\LlmsSettings;
use livehand\seo\engine\Llms\LlmsTxtLinter;
use livehand\seo\engine\Llms\LlmsTxtWriter;
use livehand\seo\engine\Llms\PageOrder;
use livehand\seo\Feature;
use livehand\seo\engine\Analytics\RequestKind;
use livehand\seo\Plugin;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The "llms.txt" screen: per site, what the file says and which pages it
 * lists, or the file written by hand, with a preview.
 *
 * The settings live in Project Config, so like the crawler policy they can
 * only be changed where admin changes are allowed.
 */
class LlmsController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Plugin::PERMISSION_SETTINGS);
        if (!Plugin::getInstance()->hasFeature(Feature::LlmsTxt)) {
            throw new NotFoundHttpException();
        }

        return true;
    }

    /**
     * @param array<string, mixed>|null $posted settings after a failed save
     * @param array<string, string>|null $errors
     */
    public function actionIndex(?array $posted = null, ?array $errors = null): Response
    {
        // Site settings, not content, so every site is offered, whatever the
        // person may edit.
        $handle = $this->request->getQueryParam('site');
        $sites = Craft::$app->getSites();
        $site = (is_string($handle) ? $sites->getSiteByHandle($handle) : null) ?? $sites->getPrimarySite();
        $plugin = Plugin::getInstance();
        $llms = $plugin->getLlms();
        $settings = $posted !== null ? LlmsSettings::fromArray($posted) : $llms->settings($site);

        $groups = $llms->groups($site);
        $rows = [];
        foreach ($settings->arrange(array_keys($groups)) as $section) {
            $group = $groups[$section->key];
            $rows[$section->key] = [
                'name' => Html::encode($group['name'])
                    . Html::tag('div', Html::encode(Craft::t('livehand-seo', '{count, plural, =1{# page} other{# pages}}', ['count' => $group['count']])), ['class' => 'light smalltext']),
                'include' => $section->include,
                'title' => $section->title,
                'description' => $section->description,
                'limit' => $section->limit,
                'order' => $section->order->value,
            ];
        }
        $links = [];
        foreach ($settings->links as $i => $link) {
            $links['row' . $i] = ['title' => $link->title, 'url' => $link->url, 'notes' => $link->notes];
        }

        $built = $llms->build($site, $settings);

        return $this->renderTemplate('livehand-seo/llms/_index', [
            'site' => $site,
            'settings' => $settings,
            'errors' => $errors ?? [],
            'sectionRows' => $rows,
            'linkRows' => $links,
            'orderOptions' => [
                ['value' => PageOrder::Auto->value, 'label' => Craft::t('livehand-seo', 'Automatic')],
                ['value' => PageOrder::Newest->value, 'label' => Craft::t('livehand-seo', 'Newest first')],
                ['value' => PageOrder::Title->value, 'label' => Craft::t('livehand-seo', 'By title')],
            ],
            'built' => $built,
            // How often known crawlers asked for it here (the evidence badge).
            'llmsRequests' => Plugin::getInstance()->getAiTraffic()->requestsOf(RequestKind::Llms, (int)$site->id),
            'served' => $settings->isCustom() ? LlmsTxtWriter::custom($settings->custom) : $built,
            'customIssues' => $settings->isCustom() ? LlmsTxtLinter::lint($settings->custom) : [],
            'homeDescription' => $llms->homeDescription($site),
            'url' => $site->hasUrls ? UrlHelper::siteUrl('llms.txt', null, null, $site->id) : null,
            'enabled' => $plugin->getSettings()->llmsTxtEnabled,
            'physicalFile' => $llms->physicalFile($site),
            'hasTemplate' => $llms->hasTemplate(),
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            throw new ForbiddenHttpException('llms.txt can only be changed where admin changes are allowed.');
        }
        $site = $this->site();

        $posted = $this->postedSettings();
        $settings = LlmsSettings::fromArray($posted);
        $errors = [];
        foreach ($settings->validate() as $field => [$message, $params]) {
            $errors[$field] = Craft::t('livehand-seo', $message, $params);
        }
        if ($errors !== []) {
            return $this->asFailure(
                Craft::t('livehand-seo', 'Couldn’t save llms.txt.'),
                [],
                ['posted' => $posted, 'errors' => $errors],
            );
        }

        Plugin::getInstance()->getLlms()->save($site, $settings);

        return $this->asSuccess(Craft::t('livehand-seo', 'llms.txt saved.'));
    }

    private function site(): Site
    {
        $siteId = (int)$this->request->getRequiredBodyParam('siteId');
        $site = Craft::$app->getSites()->getSiteById($siteId);
        if ($site === null) {
            throw new BadRequestHttpException('Unknown site.');
        }

        return $site;
    }

    /**
     * The form as LlmsSettings::fromArray() reads it. Section rows are
     * keyed by group key, in the order they were arranged.
     *
     * @return array<string, mixed>
     */
    private function postedSettings(): array
    {
        $text = fn(string $name): string => is_string($value = $this->request->getBodyParam($name)) ? $value : '';

        $sections = [];
        $postedSections = $this->request->getBodyParam('sections');
        foreach (is_array($postedSections) ? $postedSections : [] as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            $limit = $row['limit'] ?? '';
            $sections[] = [
                'key' => (string)$key,
                'include' => !empty($row['include']),
                'title' => is_string($row['title'] ?? null) ? $row['title'] : '',
                'description' => is_string($row['description'] ?? null) ? $row['description'] : '',
                // An emptied limit means the default; anything else is checked by validate().
                'limit' => is_string($limit) && trim($limit) !== '' ? (is_numeric(trim($limit)) ? (int)trim($limit) : 0) : null,
                'order' => is_string($row['order'] ?? null) ? $row['order'] : '',
            ];
        }

        $links = [];
        $postedLinks = $this->request->getBodyParam('links');
        foreach (is_array($postedLinks) ? $postedLinks : [] as $row) {
            if (is_array($row)) {
                $links[] = array_map(static fn(mixed $v): string => is_string($v) ? $v : '', array_intersect_key($row, ['title' => 1, 'url' => 1, 'notes' => 1]));
            }
        }

        return [
            'mode' => $this->request->getBodyParam('custom') ? LlmsSettings::MODE_CUSTOM : LlmsSettings::MODE_BUILT,
            'summary' => $text('summary'),
            'details' => $text('details'),
            'sections' => $sections,
            'linksTitle' => $text('linksTitle'),
            'links' => $links,
            'custom' => $text('customText'),
        ];
    }
}
