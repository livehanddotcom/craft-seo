<?php

namespace livehand\seo\controllers;

use Craft;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\web\Controller;
use livehand\seo\engine\Checks\Finding;
use livehand\seo\engine\Site\PagePath;
use livehand\seo\engine\Subject\Overrides;
use livehand\seo\Feature;
use livehand\seo\fields\SeoField;
use livehand\seo\helpers\FindingText;
use livehand\seo\helpers\Input;
use livehand\seo\helpers\PreviewHtml;
use livehand\seo\Plugin;
use livehand\seo\services\TemplatePages;
use livehand\seo\subjects\TemplatePage;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * LiveHand → Pages without an entry: the pages only a template makes that
 * somebody visited, and the ones people added, with an SEO title,
 * description and picture for each (see services\TemplatePages).
 */
class TemplatePagesController extends Controller
{
    private const PATH = 'livehand/seo/pages';

    /** The views of the list, by the name in its address. */
    private const VIEWS = ['new' => TemplatePage::FOUND, 'added' => TemplatePage::LISTED, 'ignored' => TemplatePage::IGNORED];

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requireCpRequest();
        $this->requirePermission(Plugin::PERMISSION_PAGES);
        if (!Plugin::getInstance()->hasFeature(Feature::TemplatePages)) {
            throw new ForbiddenHttpException('Pages without an entry aren’t included in this edition.');
        }

        return true;
    }

    public function actionIndex(): Response
    {
        $editable = self::editableSites();
        $allEditable = count($editable) === count(Craft::$app->getSites()->getAllSites());
        // Not "site": Craft adds that to every CP URL, which would make
        // "All sites" impossible to link to.
        $site = $this->requestedSite();
        if ($site === null && !$allEditable) {
            $site = reset($editable);
        }
        $siteIds = $site !== null ? [(int)$site->id] : array_keys($editable);

        $pages = $this->pages();
        $counts = $pages->counts($siteIds);
        $view = Input::text($this->request->getQueryParam('view', ''));
        // What's new first, for as long as there is something.
        $view = isset(self::VIEWS[$view]) ? $view : ($counts['found'] > 0 || $counts['listed'] === 0 ? 'new' : 'added');
        $state = self::VIEWS[$view];
        $total = $counts[$state];
        $pageCount = max(1, (int)ceil($total / TemplatePages::PAGE_SIZE));
        $page = min($pageCount, max(1, (int)$this->request->getQueryParam('page', 1)));
        $rows = $pages->list($siteIds, $state, ($page - 1) * TemplatePages::PAGE_SIZE, TemplatePages::PAGE_SIZE);

        return $this->renderTemplate('livehand-seo/template-pages/_index', [
            'rows' => $this->present($rows),
            // Not "view": that's Craft's own, in every template.
            'shown' => $view,
            'counts' => ['new' => $counts['found'], 'added' => $counts['listed'], 'ignored' => $counts['ignored']],
            'total' => $total,
            'page' => $page,
            'pageCount' => $pageCount,
            'site' => $site,
            'sites' => array_values($editable),
            'allSites' => $allEditable,
        ]);
    }

    /** Adding a page by its address: one nobody has visited since the plugin came. */
    public function actionNew(?string $typed = null, ?int $siteId = null, ?string $error = null): Response
    {
        $sites = self::editableSites();
        $siteId ??= (int)($this->requestedSite()->id ?? array_key_first($sites));

        return $this->screen(Craft::t('livehand-seo', 'Add a page'))
            ->action('livehand-seo/template-pages/create')
            ->redirectUrl(self::PATH . '/{id}')
            ->submitButtonLabel(Craft::t('livehand-seo', 'Add page'))
            ->contentTemplate('livehand-seo/template-pages/_new', [
                'sites' => array_values($sites),
                'siteId' => $siteId,
                'typed' => $typed ?? '',
                'error' => $error,
            ]);
    }

    /** Adds it, then opens it, to give it a description. */
    public function actionCreate(): ?Response
    {
        $this->requirePostRequest();
        $typed = Input::text($this->request->getBodyParam('uri', ''));
        $site = self::editableSites()[(int)$this->request->getRequiredBodyParam('siteId')] ?? throw new ForbiddenHttpException('You can’t edit that site.');
        $siteId = (int)$site->id;
        $uri = PagePath::from($typed, (string)$site->getBaseUrl());
        $known = $uri !== null ? $this->pages()->at($siteId, $uri) : null;
        $error = match (true) {
            $uri === null => Craft::t('livehand-seo', 'Enter the address of a page on this site, like /blog.'),
            $known?->state === TemplatePage::LISTED => Craft::t('livehand-seo', 'This page has been added already.'),
            $this->pages()->taken($siteId, [$uri]) !== [] => Craft::t('livehand-seo', 'An entry has this address. Use its SEO field instead.'),
            default => null,
        };
        if ($uri === null || $error !== null) {
            return $this->asFailure(
                Craft::t('livehand-seo', 'Couldn’t add the page.'),
                ['errors' => ['uri' => $error]],
                ['typed' => $typed, 'siteId' => $siteId, 'error' => $error],
            );
        }
        // One that was ignored has what somebody had entered for it.
        $page = $this->pages()->save($siteId, $uri, $known?->name, $known->overrides ?? new Overrides());

        return $this->saved($page, Craft::t('livehand-seo', 'Page added.'));
    }

    /** One page's name and SEO values. */
    public function actionEdit(int $pageId): Response
    {
        $page = $this->page($pageId);
        $site = self::editableSites()[$page->siteId];

        return $this->screen($page->isHome() ? Craft::t('livehand-seo', 'Homepage') : (string)$page->label())
            ->action('livehand-seo/template-pages/save')
            // Back to the view it was opened from: the next new page, or the added ones.
            ->redirectUrl(UrlHelper::cpUrl(self::PATH, $page->state === TemplatePage::FOUND ? [] : ['view' => 'added']))
            ->saveShortcutRedirectUrl(self::PATH . '/{id}')
            ->submitButtonLabel($page->state === TemplatePage::LISTED ? null : Craft::t('livehand-seo', 'Add page'))
            ->contentTemplate('livehand-seo/template-pages/_edit', [
                'page' => $page,
                'url' => TemplatePages::url($page),
                // What it's called without a name of its own.
                'heading' => $page->heading ?? PagePath::name($page->uri),
                'own' => self::ownLabels($page),
                'entry' => $this->entryAt($page),
                'gone' => isset($this->pages()->gone([$page])[$page->uri]),
                'input' => SeoField::form('seo', $page->overrides, Plugin::getInstance()->getDocuments()->previewPage($site, $page), $page->siteId),
            ]);
    }

    /** Saves an added page, or adds one with what was entered. */
    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $page = $this->posted();

        return $this->saved(
            $this->pages()->save($page->siteId, $page->uri, $page->name, $page->overrides),
            $page->state === TemplatePage::LISTED ? Craft::t('livehand-seo', 'Page saved.') : Craft::t('livehand-seo', 'Page added.'),
        );
    }

    /** What the page's tags and checks are with the values somebody is entering. */
    public function actionPreview(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $page = $this->posted();
        $preview = Plugin::getInstance()->getDocuments()->previewPage(self::editableSites()[$page->siteId], $page);

        return $this->asJson(['preview' => $preview, 'why' => PreviewHtml::parts($preview)]);
    }

    /** Adds pages as they are, without values of their own. */
    public function actionAdd(): ?Response
    {
        $this->requirePostRequest();
        $pages = $this->picked();
        $this->pages()->setState($pages, TemplatePage::LISTED);

        return $this->asSuccess(Craft::t('livehand-seo', '{count, plural, =1{1 page} other{# pages}} added.', ['count' => count($pages)]));
    }

    public function actionIgnore(): ?Response
    {
        $this->requirePostRequest();
        $pages = $this->picked();
        $this->pages()->setState($pages, TemplatePage::IGNORED);

        return $this->asSuccess(Craft::t('livehand-seo', '{count, plural, =1{1 page} other{# pages}} ignored.', ['count' => count($pages)]));
    }

    public function actionDelete(): ?Response
    {
        $this->requirePostRequest();
        $pages = $this->picked();
        $this->pages()->delete($pages);

        return $this->asSuccess(Craft::t('livehand-seo', '{count, plural, =1{1 page} other{# pages}} removed.', ['count' => count($pages)]));
    }

    // Helpers ----------------------------------------------------------------

    private function pages(): TemplatePages
    {
        return Plugin::getInstance()->getTemplatePages();
    }

    /**
     * The sites this person may edit.
     *
     * @return non-empty-array<int, Site> by ID
     */
    private static function editableSites(): array
    {
        $sites = [];
        foreach (Craft::$app->getSites()->getEditableSites() as $site) {
            $sites[(int)$site->id] = $site;
        }

        return $sites !== [] ? $sites : throw new ForbiddenHttpException('You can’t edit any site.');
    }

    /** The site in the address, or null for all of them. */
    private function requestedSite(): ?Site
    {
        $handle = Input::text($this->request->getQueryParam('forSite', ''));
        $site = $handle !== '' ? Craft::$app->getSites()->getSiteByHandle($handle) : null;

        return $site === null ? null : self::editableSites()[(int)$site->id] ?? throw new ForbiddenHttpException('You can’t edit that site.');
    }

    /** A page in a site this person may edit. */
    private function page(int $id): TemplatePage
    {
        $page = $this->pages()->get($id) ?? throw new NotFoundHttpException('Page not found');

        return isset(self::editableSites()[$page->siteId]) ? $page : throw new ForbiddenHttpException('You can’t edit that site.');
    }

    /** @return list<TemplatePage> the ticked ones that are still there */
    private function picked(): array
    {
        $ids = $this->request->getBodyParam('ids', []);
        $ids = array_unique(array_map('intval', array_filter(is_array($ids) ? $ids : [$ids], 'is_numeric')));
        $pages = array_filter(array_map(fn(int $id): ?TemplatePage => $this->pages()->get($id), $ids));
        foreach ($pages as $page) {
            if (!isset(self::editableSites()[$page->siteId])) {
                throw new ForbiddenHttpException('You can’t edit that site.');
            }
        }

        return array_values($pages);
    }

    /** The page with the values in the form. */
    private function posted(): TemplatePage
    {
        $page = $this->page((int)$this->request->getRequiredBodyParam('pageId'));
        $name = trim(Input::text($this->request->getBodyParam('name', '')));
        $values = (new SeoField())->normalizeValue($this->request->getBodyParam('seo'), null);

        return $page->with($name !== '' ? $name : null, $values instanceof Overrides ? $values : new Overrides());
    }

    private function saved(TemplatePage $page, string $message): ?Response
    {
        return $this->asSuccess($message, ['id' => $page->id], $this->getPostedRedirectUrl((object)['id' => $page->id]));
    }

    private function screen(string $title): Response
    {
        return $this->asCpScreen()
            ->title($title)
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_PAGES)
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->addCrumb(Craft::t('livehand-seo', 'Pages without an entry'), self::PATH);
    }

    /**
     * What visitors get at a page's address when it's an entry's now.
     *
     * @return array{title: string|null, editUrl: string|null}|null
     */
    private function entryAt(TemplatePage $page): ?array
    {
        $id = $this->pages()->taken($page->siteId, [$page->uri])[$page->uri] ?? null;
        $element = $id !== null ? Craft::$app->getElements()->getElementById($id, null, $page->siteId) : null;
        if ($element === null) {
            return null;
        }
        $canView = Craft::$app->getElements()->canView($element);

        return ['title' => $canView ? (string)$element : null, 'editUrl' => $canView ? $element->getCpEditUrl() : null];
    }

    /**
     * What the page's template says itself, as the form calls it.
     *
     * @return list<string>
     */
    private static function ownLabels(TemplatePage $page): array
    {
        return array_values(array_intersect_key([
            'title' => Craft::t('livehand-seo', 'SEO title'),
            'description' => Craft::t('livehand-seo', 'SEO description'),
            'ogImageRef' => Craft::t('livehand-seo', 'Social image'),
            'ogTitle' => Craft::t('livehand-seo', 'Social title'),
            'ogDescription' => Craft::t('livehand-seo', 'Social description'),
            'canonical' => Craft::t('livehand-seo', 'Canonical URL'),
        ], array_flip($page->own)));
    }

    /**
     * @param list<TemplatePage> $pages
     * @return list<array<string, mixed>>
     */
    private function present(array $pages): array
    {
        $documents = Plugin::getInstance()->getDocuments();
        $findings = $taken = $gone = [];
        foreach (array_unique(array_map(static fn(TemplatePage $page): int => $page->siteId, $pages)) as $siteId) {
            $ofSite = array_values(array_filter($pages, static fn(TemplatePage $page): bool => $page->siteId === $siteId));
            $taken[$siteId] = $this->pages()->taken($siteId, array_map(static fn(TemplatePage $page): string => $page->uri, $ofSite));
            $gone[$siteId] = $this->pages()->gone($ofSite);
            foreach ($ofSite[0]->state === TemplatePage::LISTED ? Plugin::getInstance()->getFindings()->onTemplatePages($siteId) : [] as $checked) {
                $findings[(int)$checked['page']->id] = $checked['findings'];
            }
        }

        return array_map(static function(TemplatePage $page) use ($documents, $findings, $taken, $gone): array {
            $site = self::editableSites()[$page->siteId];
            $document = $documents->resolvePage($site, $page)->document;

            return [
                'id' => $page->id,
                'name' => $page->label() ?? Craft::t('livehand-seo', 'Homepage'),
                'path' => '/' . $page->uri,
                'url' => TemplatePages::url($page),
                'editUrl' => TemplatePages::editUrl($page),
                'site' => $site,
                'template' => $page->template,
                // What the template says itself isn't known here: only that it does.
                'title' => in_array('title', $page->own, true) ? null : $document->title,
                'description' => in_array('description', $page->own, true) ? null : (string)$document->description,
                'hidden' => $page->isHiddenByTemplate() || !$document->robots->index,
                'taken' => isset($taken[$page->siteId][$page->uri]),
                'gone' => isset($gone[$page->siteId][$page->uri]),
                'checked' => isset($findings[(int)$page->id]),
                'findings' => array_map(
                    static fn(Finding $finding): array => FindingText::presentCheck($finding->id),
                    $findings[(int)$page->id] ?? [],
                ),
            ];
        }, $pages);
    }
}
