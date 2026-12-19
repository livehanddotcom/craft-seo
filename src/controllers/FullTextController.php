<?php

namespace livehand\seo\controllers;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\elements\Category;
use craft\elements\Entry;
use craft\web\Controller;
use livehand\seo\engine\Redirect\RedirectPath;
use livehand\seo\engine\Redirect\RedirectUrl;
use livehand\seo\engine\Checks\CanonicalTarget;
use livehand\seo\Feature;
use livehand\seo\helpers\Input;
use livehand\seo\Plugin;
use livehand\seo\services\Findings;
use livehand\seo\services\FullText;
use livehand\seo\services\Markdown;
use livehand\seo\sources\PageSources;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The "Full text for AI tools" screen: which fields Markdown versions and
 * llms-full.txt may publish, with a preview of a real page. What's turned
 * on is in the plugin settings.
 *
 * The choices live in Project Config, so they can only be changed where
 * admin changes are allowed.
 */
class FullTextController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Plugin::PERMISSION_SETTINGS);
        $plugin = Plugin::getInstance();
        if (!$plugin->hasFeature(Feature::MarkdownEndpoints) && !$plugin->hasFeature(Feature::LlmsFullTxt)) {
            throw new NotFoundHttpException();
        }

        return true;
    }

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();
        $types = array_values($plugin->getFullText()->types());

        return $this->renderTemplate('livehand-seo/full-text/_index', [
            'pageTypes' => array_values(array_filter($types, static fn(array $type): bool => !$type['isBlock'])),
            'blockTypes' => array_values(array_filter($types, static fn(array $type): bool => $type['isBlock'])),
            'markdownOn' => $plugin->getMarkdown()->isServing(),
            'handwrittenSites' => $plugin->getLlms()->handwrittenSites(),
            'fullOn' => $plugin->getLlms()->isFullServing(),
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            throw new ForbiddenHttpException('The fields can only be changed where admin changes are allowed.');
        }
        $fullText = Plugin::getInstance()->getFullText();
        $fullText->save($fullText->submitted((array)$this->request->getBodyParam('fields', [])));

        return $this->asSuccess(Craft::t('livehand-seo', 'Fields saved.'));
    }

    /**
     * A page's full text with the fields ticked on the screen, saved or
     * not: the page at an address, or the newest one of a type.
     */
    public function actionPreview(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $address = trim(Input::text($this->request->getBodyParam('address')));
        $element = $address !== '' ? $this->byAddress($address) : $this->newest(Input::text($this->request->getBodyParam('type')));
        $user = Craft::$app->getUser()->getIdentity();
        if ($element === null || $user === null || !Craft::$app->getElements()->canView($element, $user)) {
            return $this->asFailure($address !== ''
                ? Craft::t('livehand-seo', 'No page of yours at this address.')
                : Craft::t('livehand-seo', 'There’s no live page of this type yet.'));
        }

        $plugin = Plugin::getInstance();
        $fullText = $plugin->getFullText();
        $types = $fullText->types();

        return $fullText->withChoices($fullText->submitted((array)$this->request->getBodyParam('fields', [])), function() use ($element, $plugin, $fullText, $types): Response {
            $uid = FullText::typeUid($element);
            $published = $plugin->getMarkdown()->hasMarkdown($element);
            $names = static fn(bool $chosen): array => array_values(array_map(
                static fn(array $field): string => $field['name'],
                array_filter($types[$uid]['fields'] ?? [], static fn(array $field): bool => $fullText->allows($element, $field['handle']) === $chosen),
            ));

            return $this->asJson([
                'title' => (string)$element,
                'url' => (string)$element->getUrl(),
                'markdownUrl' => Markdown::markdownUrl((string)$element->getUrl()),
                'published' => $published,
                // Chosen fields, but the page itself is left out.
                'hidden' => !$published && $fullText->covers($element),
                'text' => $published ? $plugin->getMarkdown()->render($element) : '',
                'included' => $names(true),
                'left' => $names(false),
            ]);
        });
    }

    private function byAddress(string $address): ?Element
    {
        $sites = Craft::$app->getSites();
        $site = $sites->getPrimarySite();
        $path = RedirectPath::normalizeKeepCase($address);
        if (RedirectPath::isAbsolute($address)) {
            $located = CanonicalTarget::locate($address, Findings::siteUrls());
            $site = $located !== null ? $sites->getSiteById((int)$located[0]) : null;
            if ($located === null || $site === null) {
                return null;
            }
            $path = RedirectPath::normalizeKeepCase((string)RedirectUrl::relativeTo($address, $located[2]));
        }
        $element = Craft::$app->getElements()->getElementByUri($path === '' ? Element::HOMEPAGE_URI : $path, (int)$site->id, true);

        return $element instanceof Element ? $element : null;
    }

    /** The newest live page of a type, in the primary site if it has one there. */
    private function newest(string $uid): ?Element
    {
        $query = null;
        if (($entryType = $uid !== '' ? Craft::$app->getEntries()->getEntryTypeByUid($uid) : null) !== null) {
            $query = Entry::find()->typeId($entryType->id)->orderBy(['postDate' => SORT_DESC]);
        } elseif (($group = $uid !== '' ? Craft::$app->getCategories()->getGroupByUid($uid) : null) !== null) {
            $query = Category::find()->groupId($group->id);
        } else {
            foreach (PageSources::active() as $source) {
                if (($sourceGroup = $source->groupByUid($uid)) !== null) {
                    /** @var class-string<ElementInterface> $type */
                    $type = $source->elementType();
                    $query = $type::find();
                    $source->restrictQuery($query, $sourceGroup->id);
                    break;
                }
            }
        }
        $element = $query?->siteId('*')->unique()->preferSites([Craft::$app->getSites()->getPrimarySite()->id])->uri(':notempty:')->one();

        return $element instanceof Element ? $element : null;
    }
}
