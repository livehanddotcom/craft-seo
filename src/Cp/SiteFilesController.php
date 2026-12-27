<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Site\Data\Site;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Plugin;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use DateTimeImmutable;
use LiveHand\Seo\Engine\SiteFiles\AdsTxtLinter;
use LiveHand\Seo\Engine\SiteFiles\SecurityTxt;
use LiveHand\Seo\Engine\SiteFiles\SiteFile;

final class SiteFilesController extends Screen
{
    private const TEXT_FILES = ['ads' => SiteFile::Ads, 'appAds' => SiteFile::AppAds, 'humans' => SiteFile::Humans];

    public function index()
    {
        Gate::authorize(Plugin::PERMISSION_SETTINGS);
        $siteFiles = app(SiteFiles::class);
        $now = new DateTimeImmutable();
        $sites = [];
        foreach (app(\CraftCms\Cms\Site\Sites::class)->getAllSites() as $site) {
            $atRoot = $siteFiles->isAtHostRoot($site);
            $files = [];
            foreach (SiteFile::cases() as $file) {
                $files[$file->value] = $atRoot && $siteFiles->text($site, $file) !== null;
            }
            $sites[] = [
                'site' => $site,
                'atRoot' => $atRoot,
                'files' => $files,
                'securityStatus' => $atRoot ? $siteFiles->security($site)->status($now) : null,
            ];
        }
        $editable = array_values(array_filter($sites, static fn(array $s): bool => $s['atRoot']));
        if (count($editable) === 1 && count($sites) === 1) {
            return $this->redirect('livehand/seo/site-files/' . $editable[0]['site']->handle);
        }

        return $this->screen('site-files', Text::t('Site files'))
            ->contentTemplate('livehand-seo/site-files/_index', ['sites' => $sites, 'files' => SiteFile::cases()]);
    }

    public function edit(string $siteHandle, ?array $posted = null, ?array $errors = null)
    {
        Gate::authorize(Plugin::PERMISSION_SETTINGS);
        $site = app(\CraftCms\Cms\Site\Sites::class)->getSiteByHandle($siteHandle) ?? throw new NotFoundHttpException();
        $siteFiles = app(SiteFiles::class);
        if (!$siteFiles->isAtHostRoot($site)) {
            throw new NotFoundHttpException('Site files are served at the root of a host; this site isn’t at one.');
        }

        $values = [];
        foreach (self::TEXT_FILES as $key => $file) {
            $values[$key] = is_string($posted[$key] ?? null) ? $posted[$key] : $siteFiles->content($site, $file);
        }
        $security = $siteFiles->security($site);
        $securityInput = is_array($posted['security'] ?? null) ? $posted['security'] + $security->toInput() : $security->toInput();

        $files = [];
        foreach (SiteFile::cases() as $file) {
            $files[$file->value] = [
                'file' => $file,
                'url' => $siteFiles->url($site, $file),
                'served' => $siteFiles->text($site, $file) !== null,
                'physical' => $siteFiles->physicalFile($file) !== null,
                'template' => $siteFiles->hasTemplate($file),
            ];
        }

        return $this->screen('site-files', Text::t('Site files for {site}', ['site' => Text::name($site->getName())]), self::crumbs($siteFiles,$site))
            ->addCrumb(Text::t('Site files'),'livehand/seo/site-files')
            ->contentTemplate('livehand-seo/site-files/_edit', [
                'site' => $site,
                'values' => $values,
                'security' => $securityInput,
                'securityErrors' => $errors ?? [],
                'securityStatus' => $posted === null ? $security->status(new DateTimeImmutable()) : null,
                'adsIssues' => AdsTxtLinter::issues($values['ads']),
                'appAdsIssues' => AdsTxtLinter::issues($values['appAds']),
                'files' => $files,
            ]);
    }

    private static function crumbs(SiteFiles $siteFiles, Site $site): ?array
    {
        $sites = array_filter(app(\CraftCms\Cms\Site\Sites::class)->getAllSites()->all(), static fn(Site $s): bool => $siteFiles->isAtHostRoot($s));
        $siteCrumb = SiteMenu::crumb($sites, $site, ['path' => static fn(Site $s): string => 'livehand/seo/site-files/' . $s->handle]);

        return $siteCrumb;
    }

    public function save()
    {
        Gate::authorize(Plugin::PERMISSION_SETTINGS);
        $siteFiles = app(SiteFiles::class);
        $site = app(\CraftCms\Cms\Site\Sites::class)->getSiteById((int)$this->required('siteId'));
        if (!$site instanceof Site || !$siteFiles->isAtHostRoot($site)) {
            throw new BadRequestHttpException('Not a site at the root of a host.');
        }

        $posted = [];
        foreach (array_keys(self::TEXT_FILES) as $key) {
            $value = request()->input($key, '');
            $posted[$key] = is_string($value) ? $value : '';
        }
        $postedSecurity = request()->input('security');
        $postedSecurity = is_array($postedSecurity) ? array_map(static fn(mixed $v): string => is_string($v) ? $v : '', $postedSecurity) : [];
        $security = SecurityTxt::fromInput($postedSecurity);
        $errors = $security->errors(new DateTimeImmutable(), $postedSecurity['expires'] ?? '');
        if ($errors !== []) {
            $errors = array_map(static fn(string $e): string => Text::t($e), $errors);

            $message = Text::t('Couldn’t save security.txt.');
            if (request()->expectsJson()) {
                return $this->asFailure($message, ['errors'=>$errors]);
            }
            $this->setFailFlash($message);
            return $this->edit($site->handle,$posted + ['security'=>$postedSecurity],$errors);
        }

        foreach (self::TEXT_FILES as $key => $file) {
            $siteFiles->save($site, $file, $posted[$key]);
        }
        $siteFiles->saveSecurity($site, $security);

        $message = Text::t('Site files saved.');
        return request()->expectsJson() ? $this->asSuccess($message)
            : $this->redirect('livehand/seo/site-files/'.$site->handle)->with('success', $message);
    }
}
