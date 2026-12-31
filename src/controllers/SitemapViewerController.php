<?php

namespace livehand\seo\controllers;

use Craft;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\web\Controller;
use livehand\seo\engine\Sitemap\CustomUrls;
use livehand\seo\engine\Sitemap\NewsSitemap as NewsRules;
use livehand\seo\helpers\Dates;
use livehand\seo\helpers\SiteMenu;
use livehand\seo\Plugin;
use livehand\seo\services\Sitemaps;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The CP sitemap viewer: which pages each site's sitemap lists, readable
 * by people (no XSLT on the public files).
 */
class SitemapViewerController extends Controller
{
    /** URLs per page in the viewer. */
    private const PER_PAGE = 100;

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Plugin::PERMISSION_DEFAULTS);

        return true;
    }

    public function actionIndex(): Response
    {
        $sitemaps = Plugin::getInstance()->getSitemaps();
        $sites = [];
        $news = Plugin::getInstance()->getNewsSitemap();
        $templatePages = Plugin::getInstance()->getTemplatePages();
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $sites[] = [
                'site' => $site,
                'groups' => $sitemaps->groups($site),
                // The pages without an entry that people added are in the file of custom URLs.
                'withoutEntry' => count($templatePages->sitemapRows($site)),
                'news' => $news->isActive($site) ? ['url' => $news->url($site), 'count' => count($news->articles($site))] : null,
            ];
        }

        return $this->renderTemplate('livehand-seo/sitemaps/_index', [
            'sites' => $sites,
            'enabled' => Plugin::getInstance()->getSettings()->sitemapsEnabled,
            // What /sitemap.xml was before the plugin: a file the web server serves first, or a template it replaces.
            'physicalFile' => is_file((string)Craft::getAlias('@webroot/sitemap.xml', false)),
            'hasTemplate' => Craft::$app->getView()->doesTemplateExist('sitemap.xml', \craft\web\View::TEMPLATE_MODE_SITE),
            'canEditPages' => $templatePages->isAvailable() && Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_PAGES),
            'newsAvailable' => $news->available(),
            'indexNow' => Plugin::getInstance()->hasFeature(\livehand\seo\Feature::IndexNow) ? [
                'off' => Plugin::getInstance()->getIndexNow()->inactiveReason(),
                'key' => Plugin::getInstance()->getIndexNow()->key(),
                'recent' => array_map(
                    static fn(array $row): array => ['dateCreated' => Dates::local($row['dateCreated'])] + $row,
                    Plugin::getInstance()->getIndexNow()->recent(),
                ),
            ] : null,
        ]);
    }

    public function actionGroup(string $siteHandle, string $name): Response
    {
        $site = Craft::$app->getSites()->getSiteByHandle($siteHandle);
        $sitemaps = Plugin::getInstance()->getSitemaps();
        $groupKey = $sitemaps->groupKeyForName($name);
        $group = null;
        foreach ($site ? $sitemaps->groups($site) : [] as $candidate) {
            if ($candidate['key'] === $groupKey) {
                $group = $candidate;
            }
        }
        if ($site === null || $group === null) {
            throw new NotFoundHttpException();
        }

        $pageCount = max(1, (int)ceil($group['count'] / self::PER_PAGE));
        $page = min($pageCount, max(1, (int)$this->request->getQueryParam('page', 1)));

        // The same list in another site, where that site has it.
        $withGroup = array_filter(
            Craft::$app->getSites()->getAllSites(),
            static fn(Site $s): bool => $s->id === $site->id
                || in_array($groupKey, array_column($sitemaps->groups($s), 'key'), true),
        );
        $siteCrumb = SiteMenu::crumb($withGroup, $site, ['path' => static fn(Site $s): string => "livehand/seo/sitemaps/{$s->handle}/{$name}"]);

        return $this->renderTemplate('livehand-seo/sitemaps/_group', [
            'siteCrumb' => $siteCrumb,
            'site' => $site,
            'group' => $group,
            'rows' => $sitemaps->rows($site, $group['key'], ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            'page' => $page,
            'pageCount' => $pageCount,
            'perPage' => self::PER_PAGE,
        ]);
    }

    /**
     * A site's custom sitemap URLs and other sitemaps.
     *
     * @param array<array-key, mixed>|null $urls posted rows after a failed save
     * @param array<array-key, mixed>|null $sitemaps
     * @param array<string, array<int, string>>|null $errors
     */
    public function actionEditCustom(string $siteHandle, ?array $urls = null, ?array $sitemaps = null, ?array $errors = null): Response
    {
        $site = Craft::$app->getSites()->getSiteByHandle($siteHandle) ?? throw new NotFoundHttpException();
        $custom = Plugin::getInstance()->getSitemaps()->custom($site->uid);
        $readOnly = !Craft::$app->getConfig()->getGeneral()->allowAdminChanges;

        $response = $this->asCpScreen()
            ->title(Craft::t('livehand-seo', 'Custom sitemap URLs for {site}', ['site' => $site->getName()]))
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_SITEMAPS)
            ->crumbs(array_values(array_filter([
                SiteMenu::crumb(Craft::$app->getSites()->getAllSites(), $site, ['path' => static fn(Site $s): string => "livehand/seo/sitemaps/{$s->handle}/custom"]),
                ['label' => Plugin::getInstance()->productName(), 'url' => UrlHelper::cpUrl(Plugin::NAV_URL)],
                ['label' => Craft::t('livehand-seo', 'Sitemaps'), 'url' => UrlHelper::cpUrl('livehand/seo/sitemaps')],
            ])))
            ->contentTemplate('livehand-seo/sitemaps/_custom', [
                'site' => $site,
                'urls' => self::tableRows($urls ?? $custom['urls']),
                'sitemaps' => self::tableRows($sitemaps ?? $custom['sitemaps']),
                'urlErrors' => self::errorLines($errors['urls'] ?? [], $urls ?? []),
                'sitemapErrors' => self::errorLines($errors['sitemaps'] ?? [], $sitemaps ?? []),
                'canEditPages' => Plugin::getInstance()->getTemplatePages()->isAvailable() && Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_PAGES),
                'readOnly' => $readOnly,
            ]);
        if ($readOnly) {
            return $response->noticeHtml(Craft::t('livehand-seo', 'Custom sitemap URLs are stored in project config. Change them where admin changes are allowed, then deploy.'));
        }

        return $response
            ->action('livehand-seo/sitemap-viewer/save-custom')
            ->redirectUrl('livehand/seo/sitemaps');
    }

    public function actionSaveCustom(): ?Response
    {
        $this->requirePostRequest();
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            throw new ForbiddenHttpException('Custom sitemap URLs can only be changed where admin changes are allowed.');
        }
        $site = Craft::$app->getSites()->getSiteById((int)$this->request->getRequiredBodyParam('siteId'), true)
            ?? throw new NotFoundHttpException();
        $sitemaps = Plugin::getInstance()->getSitemaps();
        $postedUrls = Sitemaps::entries(self::postedDates((array)($this->request->getBodyParam('urls') ?: [])));
        $postedSitemaps = Sitemaps::entries(self::postedDates((array)($this->request->getBodyParam('sitemaps') ?: [])));

        $baseUrl = (string)$site->getBaseUrl();
        $errors = [
            'urls' => CustomUrls::errors($postedUrls, $baseUrl),
            'sitemaps' => CustomUrls::errors($postedSitemaps, $baseUrl),
        ];
        if ($errors['urls'] !== [] || $errors['sitemaps'] !== []) {
            $translated = array_map(static fn(array $list): array => array_map(static fn(string $e): string => Craft::t('livehand-seo', $e), $list), $errors);

            return $this->asFailure(
                Craft::t('livehand-seo', 'Couldn’t save the custom sitemap URLs.'),
                ['errors' => $translated],
                ['urls' => $postedUrls, 'sitemaps' => $postedSitemaps, 'errors' => $translated],
            );
        }

        $sitemaps->saveCustom($site->uid, $postedUrls, $postedSitemaps);

        return $this->asSuccess(Craft::t('livehand-seo', 'Custom sitemap URLs saved.'));
    }

    /**
     * The Google News sitemap settings: which sections are news, and the
     * publication's name.
     */
    public function actionEditNews(): Response
    {
        $news = Plugin::getInstance()->getNewsSitemap();
        if (!$news->available()) {
            throw new NotFoundHttpException();
        }
        $settings = $news->settings();
        $readOnly = !Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
        $sites = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $active = $news->isActive($site);
            $sites[] = [
                'site' => $site,
                'name' => $settings['names'][$site->uid] ?? '',
                'defaultName' => $news->defaultName($site),
                'language' => NewsRules::language($site->language),
                'active' => $active,
                'url' => $news->url($site),
                'count' => $active ? count($news->articles($site)) : 0,
            ];
        }

        $response = $this->asCpScreen()
            ->title(Craft::t('livehand-seo', 'Google News sitemap'))
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_SITEMAPS)
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->addCrumb(Craft::t('livehand-seo', 'Sitemaps'), 'livehand/seo/sitemaps')
            ->contentTemplate('livehand-seo/sitemaps/_news', [
                'sections' => $news->candidateSections(),
                'selected' => $settings['sections'],
                'sites' => $sites,
                'readOnly' => $readOnly,
            ]);
        if ($readOnly) {
            return $response->noticeHtml(Craft::t('livehand-seo', 'The Google News sitemap settings are stored in project config. Change them where admin changes are allowed, then deploy.'));
        }

        return $response
            ->action('livehand-seo/sitemap-viewer/save-news')
            ->redirectUrl('livehand/seo/sitemaps/news');
    }

    public function actionSaveNews(): ?Response
    {
        $this->requirePostRequest();
        $news = Plugin::getInstance()->getNewsSitemap();
        if (!$news->available()) {
            throw new NotFoundHttpException();
        }
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            throw new ForbiddenHttpException('The Google News sitemap settings can only be changed where admin changes are allowed.');
        }
        $sections = $this->request->getBodyParam('sections');
        $names = $this->request->getBodyParam('names');
        $news->save(is_array($sections) ? $sections : [], is_array($names) ? $names : []);

        return $this->asSuccess(Craft::t('livehand-seo', 'Google News sitemap saved.'));
    }

    /**
     * Rows with the date picker's value (a date in the person's format, and
     * their time zone) as a YYYY-MM-DD date. The day they picked is kept:
     * it isn't moved to another time zone. Text dates pass through.
     *
     * @param array<array-key, mixed> $rows
     * @return array<array-key, mixed>
     */
    private static function postedDates(array $rows): array
    {
        foreach ($rows as $i => $row) {
            if (!is_array($row) || !is_array($row['lastmod'] ?? null)) {
                continue;
            }
            $date = trim((string)($row['lastmod']['date'] ?? ''));
            $parsed = $date !== '' ? \craft\helpers\DateTimeHelper::toDateTime($row['lastmod'], false, false) : false;
            // A date that can't be read stays as typed, so the check names it.
            $rows[$i]['lastmod'] = $parsed instanceof \DateTime ? $parsed->format('Y-m-d') : $date;
        }

        return $rows;
    }

    /**
     * Rows for an editable table.
     *
     * @param array<array-key, mixed> $entries
     * @return list<array{url: string, lastmod: string}>
     */
    private static function tableRows(array $entries): array
    {
        // The date field can only show a date: one typed wrong is named in the errors instead.
        return array_map(static fn(array $e): array => [
            'url' => $e['url'],
            'lastmod' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($e['lastmod'] ?? '')) === 1 ? $e['lastmod'] : '',
        ], Sitemaps::entries($entries));
    }

    /**
     * Errors as lines that name the URL they're about.
     *
     * @param array<array-key, mixed> $errors keyed by row position; -1 for the whole list
     * @param array<array-key, mixed> $entries
     * @return list<string>
     */
    private static function errorLines(array $errors, array $entries): array
    {
        $entries = Sitemaps::entries($entries);
        $lines = [];
        foreach ($errors as $i => $message) {
            $url = $entries[(int)$i]['url'] ?? '';
            $lines[] = (int)$i >= 0 && $url !== '' ? $url . ': ' . $message : (string)$message;
        }

        return $lines;
    }
}
