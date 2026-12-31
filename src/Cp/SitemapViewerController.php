<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Feature;
use CraftCms\Cms\Site\Data\Site;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Plugin;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use LiveHand\Seo\Engine\Sitemap\CustomUrls;
use LiveHand\Seo\Engine\Sitemap\NewsSitemap as NewsRules;
use LiveHand\Seo\Publishing\Files;
use LiveHand\Seo\Publishing\PageList;

final class SitemapViewerController extends Screen
{
    private const PER_PAGE = 100;

    public function index()
    {
        Gate::authorize(Plugin::PERMISSION_DEFAULTS);
        $sitemaps = app(Sitemaps::class);
        $sites = [];
        $news = app(NewsSitemap::class);
        foreach (app(\CraftCms\Cms\Site\Sites::class)->getAllSites() as $site) {
            $articles = app(Files::class)->articles($site);
            $sites[] = [
                'site' => $site,
                'custom' => $sitemaps->custom($site->uid),
                'groups' => $sitemaps->groups($site),
                // The pages without an entry that people listed are in the file of custom URLs.
                'withoutEntry' => $site->hasUrls ? count(PageList::sitemapRows($site)) : 0,
                'news' => $articles !== null ? ['url' => $news->url($site), 'count' => count($articles)] : null,
            ];
        }

        return $this->screen(Text::t('Sitemaps'))->contentTemplate('livehand-seo/sitemaps/_index', [
            'sites' => $sites,
            'indexNow' => Feature::IndexNow->enabled() ? [
                'off' => app(\LiveHand\Seo\Background\IndexNow::class)->inactiveReason(),
                'key' => app(\LiveHand\Seo\Background\IndexNow::class)->key(),
                'recent' => app(\LiveHand\Seo\Background\IndexNow::class)->recent(),
            ] : null,
            'siteNames' => app(\CraftCms\Cms\Site\Sites::class)->getAllSites(true)->keyBy('id')->all(),
            'siteBase' => app(\CraftCms\Cms\Site\Sites::class)->getCurrentSite()->getBaseUrl(),
            'enabled' => Plugin::settings()->sitemapsEnabled,
            // What /sitemap.xml was before the plugin: a file the web server serves first, or a template it replaces.
            'physicalFile' => is_file(public_path('sitemap.xml')),
            'hasTemplate' => is_file(resource_path('views/sitemap.xml.twig')),
            'canEditPages' => self::canEditPages(),
            'newsAvailable' => Feature::NewsSitemap->enabled(),
            'canChangeSettings' => \CraftCms\Cms\currentUser()?->isAdmin() && app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges,
        ]);
    }

    public function group(string $siteHandle, string $name)
    {
        Gate::authorize(Plugin::PERMISSION_DEFAULTS);
        $site = app(\CraftCms\Cms\Site\Sites::class)->getSiteByHandle($siteHandle);
        $sitemaps = app(Sitemaps::class);
        $group = null;
        foreach ($site ? $sitemaps->groups($site) : [] as $candidate) {
            if ($candidate['name'] === $name) {
                $group = $candidate;
            }
        }
        if ($site === null || $group === null) {
            throw new NotFoundHttpException();
        }

        $pageCount = max(1, (int)ceil($group['count'] / self::PER_PAGE));
        $page = min($pageCount, max(1, (int)request()->query('page', '1')));

        // The same list in another site, where that site has it.
        $withGroup = array_filter(
            app(\CraftCms\Cms\Site\Sites::class)->getAllSites()->all(),
            static fn(Site $s): bool => $s->id === $site->id
                || in_array($group['key'], array_column($sitemaps->groups($s), 'key'), true),
        );
        $siteCrumb = SiteMenu::crumb($withGroup, $site, ['path' => static fn(Site $s): string => "livehand/seo/sitemaps/{$s->handle}/{$name}"]);

        return $this->screen($group['label'],$siteCrumb)->addCrumb(Text::t('Sitemaps'),'livehand/seo/sitemaps')->contentTemplate('livehand-seo/sitemaps/_group', [
            'siteCrumb' => $siteCrumb,
            'site' => $site,
            'group' => $group,
            'rows' => $sitemaps->rows($site, $group['sectionId'], ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            'page' => $page,
            'pageCount' => $pageCount,
            'perPage' => self::PER_PAGE,
        ]);
    }

    public function editCustom(string $siteHandle, ?array $urls = null, ?array $sitemaps = null, ?array $errors = null)
    {
        Gate::authorize(Plugin::PERMISSION_DEFAULTS);
        $site = app(\CraftCms\Cms\Site\Sites::class)->getSiteByHandle($siteHandle) ?? throw new NotFoundHttpException();
        $custom = app(Sitemaps::class)->custom($site->uid);
        $readOnly = !app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges;

        return $this->screen(Text::t('Custom sitemap URLs for {site}', ['site' => Text::name($site->getName())]), SiteMenu::crumb(app(\CraftCms\Cms\Site\Sites::class)->getAllSites()->all(), $site, ['path' => static fn(Site $s): string => "livehand/seo/sitemaps/{$s->handle}/custom"]))
            ->addCrumb(Text::t('Sitemaps'),'livehand/seo/sitemaps')
            ->contentTemplate('livehand-seo/sitemaps/_custom', [
                'site' => $site,
                'urls' => self::tableRows($urls ?? $custom['urls']),
                'sitemaps' => self::tableRows($sitemaps ?? $custom['sitemaps']),
                'urlErrors' => self::errorLines($errors['urls'] ?? [], $urls ?? []),
                'sitemapErrors' => self::errorLines($errors['sitemaps'] ?? [], $sitemaps ?? []),
                'canEditPages' => self::canEditPages(),
                'readOnly' => $readOnly,
            ]);
    }

    public function saveCustom()
    {
        Gate::authorize(Plugin::PERMISSION_DEFAULTS);
        if (!app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges) {
            throw new AccessDeniedHttpException('Custom sitemap URLs can only be changed where admin changes are allowed.');
        }
        $site = app(\CraftCms\Cms\Site\Sites::class)->getSiteById((int)$this->required('siteId'), true)
            ?? throw new NotFoundHttpException();
        $sitemaps = app(Sitemaps::class);
        $postedUrls = Sitemaps::entries((array)(request()->input('urls') ?: []));
        $postedSitemaps = Sitemaps::entries((array)(request()->input('sitemaps') ?: []));

        $baseUrl = (string)$site->getBaseUrl();
        $errors = [
            'urls' => CustomUrls::errors($postedUrls, $baseUrl),
            'sitemaps' => CustomUrls::errors($postedSitemaps, $baseUrl),
        ];
        if ($errors['urls'] !== [] || $errors['sitemaps'] !== []) {
            $translated = array_map(static fn(array $list): array => array_map(static fn(string $e): string => Text::t($e), $list), $errors);

            if (!request()->expectsJson()) {
                $this->setFailFlash(Text::t('Couldn’t save the custom sitemap URLs.'));
                return $this->editCustom($site->handle,$postedUrls,$postedSitemaps,$translated);
            }
            return $this->asFailure(
                Text::t('Couldn’t save the custom sitemap URLs.'),
                ['errors' => $translated],
            );
        }

        $sitemaps->saveCustom($site->uid, $postedUrls, $postedSitemaps);

        $message = Text::t('Custom sitemap URLs saved.');
        return request()->expectsJson() ? $this->asSuccess($message)
            : $this->redirect('livehand/seo/sitemaps')->with('success', $message);
    }

    public function editNews()
    {
        Gate::authorize(Plugin::PERMISSION_DEFAULTS);
        $news = app(NewsSitemap::class);
        $settings = $news->settings();
        $readOnly = !app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges;
        $sites = [];
        foreach (app(\CraftCms\Cms\Site\Sites::class)->getAllSites() as $site) {
            $articles = app(Files::class)->articles($site);
            $sites[] = [
                'site' => $site,
                'name' => $settings['names'][$site->uid] ?? '',
                'defaultName' => $news->defaultName($site),
                'language' => NewsRules::language($site->language),
                'active' => $articles !== null,
                'url' => $news->url($site),
                'count' => count($articles ?? []),
            ];
        }

        return $this->screen(Text::t('Google News sitemap'))
            ->addCrumb(Text::t('Sitemaps'),'livehand/seo/sitemaps')
            ->contentTemplate('livehand-seo/sitemaps/_news', [
                'sections' => $news->candidateSections(),
                'selected' => $settings['sections'],
                'sites' => $sites,
                'readOnly' => $readOnly,
            ]);
    }

    public function saveNews()
    {
        Gate::authorize(Plugin::PERMISSION_DEFAULTS);
        $news = app(NewsSitemap::class);
        if (!app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges) {
            throw new AccessDeniedHttpException('The Google News sitemap settings can only be changed where admin changes are allowed.');
        }
        $sections = request()->input('sections');
        $names = request()->input('names');
        $news->save(is_array($sections) ? $sections : [], is_array($names) ? $names : []);

        $message = Text::t('Google News sitemap saved.');
        return request()->expectsJson() ? $this->asSuccess($message)
            : $this->redirect('livehand/seo/sitemaps/news')->with('success', $message);
    }

    /** Whether this person can add pages without an entry on their own screen. */
    private static function canEditPages(): bool
    {
        return Feature::TemplatePages->enabled() && Gate::allows(Plugin::PERMISSION_PAGES);
    }

    private static function tableRows(array $entries): array
    {
        // The date field can only show a date: one typed wrong is named in the errors instead.
        return array_map(static fn(array $e): array => [
            'url' => $e['url'],
            'lastmod' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($e['lastmod'] ?? '')) === 1 ? $e['lastmod'] : '',
        ], Sitemaps::entries($entries));
    }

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
