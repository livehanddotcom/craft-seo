<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Url;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Engine\Checks\Finding;
use LiveHand\Seo\Engine\Site\PagePath;
use LiveHand\Seo\Engine\Subject\Overrides;
use LiveHand\Seo\Field\FieldHtml;
use LiveHand\Seo\Field\SeoField;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\Documents;
use LiveHand\Seo\Publishing\PageList;
use LiveHand\Seo\Publishing\TemplatePage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function CraftCms\Cms\currentUserElement;

/**
 * LiveHand → Pages without an entry: the pages only a template makes that somebody visited,
 * and the ones people added, with an SEO title, description and picture for each (see
 * Publishing\PageList).
 */
final class TemplatePagesController extends Screen
{
    private const PATH = 'livehand/seo/pages';

    /** The views of the list, by the name in its address */
    private const VIEWS = ['new' => TemplatePage::FOUND, 'added' => TemplatePage::LISTED, 'ignored' => TemplatePage::IGNORED];

    /** What the form's inputs are called, as an entry's field would be */
    private const HANDLE = 'seo';

    public function index(): CpScreenResponse
    {
        Gate::authorize(Plugin::PERMISSION_PAGES);
        $editable = self::editableSites();
        $allEditable = count($editable) === count(app(Sites::class)->getAllSites());
        // Not "site": Craft adds that to every CP URL, which would make
        // "All sites" impossible to link to.
        $site = self::chosenSite();
        if ($site === null && !$allEditable) {
            $site = reset($editable);
        }
        $siteIds = $site !== null ? [(int)$site->id] : array_keys($editable);

        $counts = PageList::counts($siteIds);
        $view = Input::text(request()->query('view', ''));
        // What's new first, for as long as there is something.
        $view = isset(self::VIEWS[$view]) ? $view : ($counts['found'] > 0 || $counts['listed'] === 0 ? 'new' : 'added');
        $state = self::VIEWS[$view];
        $total = $counts[$state];
        $pageCount = max(1, (int)ceil($total / PageList::PAGE_SIZE));
        $page = min($pageCount, max(1, (int)request()->query('page', '1')));

        return $this->screen(Text::t('Pages without an entry'), SiteMenu::crumb(array_values($editable), $site, ['allSites' => $allEditable]))
            ->contentTemplate('livehand-seo/template-pages/_index', [
                'rows' => self::present(PageList::list($siteIds, $state, ($page - 1) * PageList::PAGE_SIZE, PageList::PAGE_SIZE)),
                'shown' => $view,
                'counts' => ['new' => $counts['found'], 'added' => $counts['listed'], 'ignored' => $counts['ignored']],
                'total' => $total,
                'page' => $page,
                'pageCount' => $pageCount,
                'site' => $site,
                'sites' => array_values($editable),
            ]);
    }

    /** Adding a page by its address: one nobody has visited since the plugin came. */
    public function new(?string $typed = null, ?int $siteId = null, ?string $error = null): CpScreenResponse
    {
        Gate::authorize(Plugin::PERMISSION_PAGES);
        $sites = self::editableSites();

        return $this->screen(Text::t('Add a page'))->addCrumb(Text::t('Pages without an entry'), self::PATH)
            ->contentTemplate('livehand-seo/template-pages/_new', [
                'sites' => array_values($sites),
                'siteId' => $siteId ?? (int)(self::chosenSite()->id ?? array_key_first($sites)),
                'typed' => $typed ?? '',
                'error' => $error,
            ]);
    }

    /** Adds it, then opens it, to give it a description. */
    public function create()
    {
        Gate::authorize(Plugin::PERMISSION_PAGES);
        $typed = Input::text(request()->input('uri'));
        $site = self::editableSites()[(int)Input::text($this->required('siteId'))] ?? throw new AccessDeniedHttpException('You can’t edit that site.');
        $siteId = (int)$site->id;
        $uri = PagePath::from($typed, (string)$site->getBaseUrl());
        $known = $uri !== null ? PageList::at($siteId, $uri) : null;
        $error = match (true) {
            $uri === null => Text::t('Enter the address of a page on this site, like /blog.'),
            $known?->state === TemplatePage::LISTED => Text::t('This page has been added already.'),
            PageList::taken($siteId, [$uri]) !== [] => Text::t('An entry has this address. Use its SEO field instead.'),
            default => null,
        };
        if ($uri === null || $error !== null) {
            if (request()->expectsJson()) {
                return $this->asFailure(Text::t('Couldn’t add the page.'), ['errors' => ['uri' => $error]]);
            }
            $this->setFailFlash(Text::t('Couldn’t add the page.'));

            return $this->new($typed, $siteId, $error);
        }
        // One that was ignored has what somebody had entered for it.
        $page = PageList::save($siteId, $uri, $known?->name, $known->overrides ?? new Overrides());

        return $this->saved(Text::t('Page added.'), PageList::editUrl($page), $page);
    }

    /** One page's name and SEO values */
    public function edit(int $pageId): CpScreenResponse
    {
        Gate::authorize(Plugin::PERMISSION_PAGES);
        $page = self::page($pageId);
        $site = self::editableSites()[$page->siteId];
        $image = $page->overrides->ogImageRef;

        return $this->screen($page->label() ?? Text::t('Homepage'))->addCrumb(Text::t('Pages without an entry'), self::PATH)
            ->contentTemplate('livehand-seo/template-pages/_edit', [
                'page' => $page,
                'url' => PageList::url($page),
                // What it's called without a name of its own.
                'heading' => $page->heading ?? PagePath::name($page->uri),
                'own' => self::ownLabels($page),
                'entry' => self::entryAt($page),
                'gone' => isset(PageList::gone([$page])[$page->uri]),
                'handle' => self::HANDLE,
                // Any site: a volume can keep an asset in one site only.
                'image' => $image !== null && $image !== ''
                    ? Asset::find()->id((int)$image)->site('*')->preferSites([$page->siteId])->unique()->one() : null,
            ] + self::around($site, $page));
    }

    /** Saves an added page, or adds one with what was entered. */
    public function save()
    {
        Gate::authorize(Plugin::PERMISSION_PAGES);
        $page = $this->posted();
        $saved = PageList::save($page->siteId, $page->uri, $page->name, $page->overrides);

        // Back to the view it was opened from: the next new page, or the added ones.
        return $page->state === TemplatePage::LISTED
            ? $this->saved(Text::t('Page saved.'), Url::cpUrl(self::PATH, ['view' => 'added']), $saved)
            : $this->saved(Text::t('Page added.'), Url::cpUrl(self::PATH), $saved);
    }

    /** What the page's tags and checks are with the values somebody is entering */
    public function preview()
    {
        Gate::authorize(Plugin::PERMISSION_PAGES);
        $page = $this->posted();

        return response()->json(self::around(self::editableSites()[$page->siteId], $page));
    }

    /** Adds pages as they are, without values of their own. */
    public function add()
    {
        $pages = $this->picked();
        PageList::setState($pages, TemplatePage::LISTED);

        return $this->asSuccess(Text::t('{count, plural, =1{1 page} other{# pages}} added.', ['count' => count($pages)]));
    }

    public function ignore()
    {
        $pages = $this->picked();
        PageList::setState($pages, TemplatePage::IGNORED);

        return $this->asSuccess(Text::t('{count, plural, =1{1 page} other{# pages}} ignored.', ['count' => count($pages)]));
    }

    public function delete()
    {
        $pages = $this->picked();
        PageList::delete($pages);

        return $this->asSuccess(Text::t('{count, plural, =1{1 page} other{# pages}} removed.', ['count' => count($pages)]));
    }

    // Helpers ----------------------------------------------------------------

    /**
     * The sites this person may edit.
     *
     * @return non-empty-array<int,Site> By ID
     */
    private static function editableSites(): array
    {
        $sites = app(Sites::class)->getEditableSites()->keyBy('id')->all();

        return $sites !== [] ? $sites : throw new AccessDeniedHttpException('You can’t edit any site.');
    }

    /** The site in the address, or null for all of them */
    private static function chosenSite(): ?Site
    {
        $handle = Input::text(request()->query('forSite', ''));
        $site = $handle !== '' ? app(Sites::class)->getSiteByHandle($handle) : null;

        return $site === null ? null : self::editableSites()[(int)$site->id] ?? throw new AccessDeniedHttpException('You can’t edit that site.');
    }

    /** A page in a site this person may edit */
    private static function page(int $id): TemplatePage
    {
        $page = PageList::get($id) ?? throw new NotFoundHttpException('Page not found');

        return isset(self::editableSites()[$page->siteId]) ? $page : throw new AccessDeniedHttpException('You can’t edit that site.');
    }

    /** @return list<TemplatePage> The ticked ones that are still there */
    private function picked(): array
    {
        Gate::authorize(Plugin::PERMISSION_PAGES);
        $ids = request()->input('ids', []);
        $ids = array_unique(array_map(intval(...), array_filter(is_array($ids) ? $ids : [$ids], is_numeric(...))));
        $pages = array_values(array_filter(array_map(PageList::get(...), $ids)));
        if (array_diff(array_map(static fn (TemplatePage $page) => $page->siteId, $pages), array_keys(self::editableSites()))) {
            throw new AccessDeniedHttpException('You can’t edit that site.');
        }

        return $pages;
    }

    /** The page with the values in the form */
    private function posted(): TemplatePage
    {
        $page = self::page((int)Input::text($this->required('pageId')));
        $values = request()->input('page');
        $values = is_array($values) ? $values : [];
        $name = trim(Input::text($values['name'] ?? null));

        return $page->with($name !== '' ? $name : null, (new SeoField())->normalizeValue($values[self::HANDLE] ?? null, null));
    }

    private function saved(string $message, string $url, TemplatePage $page)
    {
        return request()->expectsJson()
            ? $this->asSuccess($message, ['id' => $page->id])
            : redirect($url)->with('success', $message);
    }

    /**
     * What an entry's SEO field shows around its inputs, for this page.
     *
     * @return array{defaults: array<string,mixed>, parts: array<string,string>}
     */
    private static function around(Site $site, TemplatePage $page): array
    {
        $preview = (new Documents())->previewPage($site, $page);

        return ['defaults' => $preview['defaults'], 'parts' => FieldHtml::parts("page-$page->id", self::HANDLE, $preview)];
    }

    /**
     * What visitors get at a page's address when it's an entry's now.
     *
     * @return array{title: ?string, editUrl: ?string}|null
     */
    private static function entryAt(TemplatePage $page): ?array
    {
        $id = PageList::taken($page->siteId, [$page->uri])[$page->uri] ?? null;
        $element = $id !== null ? app(Elements::class)->getElementById($id, null, $page->siteId) : null;
        if ($element === null) {
            return null;
        }
        $user = currentUserElement();
        $canView = $user !== null && $element->canView($user);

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
            'title' => Text::t('SEO title'),
            'description' => Text::t('SEO description'),
            'ogImageRef' => Text::t('Social image'),
            'ogTitle' => Text::t('Social title'),
            'ogDescription' => Text::t('Social description'),
            'canonical' => Text::t('Canonical URL'),
        ], array_flip($page->own)));
    }

    /**
     * @param list<TemplatePage> $pages In the same view
     * @return list<array<string,mixed>>
     */
    private static function present(array $pages): array
    {
        $sites = self::editableSites();
        $documents = new Documents();
        $findings = $taken = $gone = [];
        foreach (array_unique(array_map(static fn (TemplatePage $page) => $page->siteId, $pages)) as $siteId) {
            $ofSite = array_values(array_filter($pages, static fn (TemplatePage $page) => $page->siteId === $siteId));
            $taken[$siteId] = PageList::taken($siteId, array_map(static fn (TemplatePage $page) => $page->uri, $ofSite));
            $gone[$siteId] = PageList::gone($ofSite);
            foreach ($ofSite[0]->state === TemplatePage::LISTED ? app(Findings::class)->onTemplatePages($siteId) : [] as $checked) {
                $findings[(int)$checked['page']->id] = $checked['findings'];
            }
        }

        return array_map(static function (TemplatePage $page) use ($sites, $documents, $findings, $taken, $gone): array {
            $document = $documents->resolvePage($sites[$page->siteId], $page)->document;

            return [
                'id' => $page->id,
                'name' => $page->label() ?? Text::t('Homepage'),
                'path' => '/'.$page->uri,
                'url' => PageList::url($page),
                'editUrl' => PageList::editUrl($page),
                'site' => $sites[$page->siteId],
                // What the template says itself isn't known here: only that it does.
                'title' => in_array('title', $page->own, true) ? null : $document->title,
                'description' => in_array('description', $page->own, true) ? null : (string)$document->description,
                'hidden' => $page->isHiddenByTemplate() || !$document->robots->index,
                'taken' => isset($taken[$page->siteId][$page->uri]),
                'gone' => isset($gone[$page->siteId][$page->uri]),
                'checked' => isset($findings[(int)$page->id]),
                'findings' => array_map(static fn (Finding $finding) => FindingText::presentCheck($finding->id), $findings[(int)$page->id] ?? []),
            ];
        }, $pages);
    }
}
