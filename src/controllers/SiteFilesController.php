<?php

namespace livehand\seo\controllers;

use Craft;
use craft\helpers\DateTimeHelper;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\web\Controller;
use DateTimeImmutable;
use DateTimeZone;
use livehand\seo\engine\SiteFiles\AdsTxtLinter;
use livehand\seo\engine\SiteFiles\SecurityTxt;
use livehand\seo\engine\SiteFiles\SiteFile;
use livehand\seo\helpers\SiteMenu;
use livehand\seo\Plugin;
use livehand\seo\services\SiteFiles;
use Throwable;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * LiveHand → Site files: ads.txt, app-ads.txt, security.txt and humans.txt
 * per site. Content, so editable where admin changes are off too.
 */
class SiteFilesController extends Controller
{
    /** The text files, by the name their textarea posts. */
    private const TEXT_FILES = ['ads' => SiteFile::Ads, 'appAds' => SiteFile::AppAds, 'humans' => SiteFile::Humans];

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        if (!$this->siteFiles()->available()) {
            throw new NotFoundHttpException();
        }
        $this->requirePermission(Plugin::PERMISSION_SETTINGS);

        return true;
    }

    /** Every site and what it serves; straight to the editor when only one site can have files. */
    public function actionIndex(): Response
    {
        $siteFiles = $this->siteFiles();
        $now = new DateTimeImmutable();
        $sites = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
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

        return $this->asCpScreen()
            ->title(Craft::t('livehand-seo', 'Site files'))
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_SITE_FILES)
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->contentTemplate('livehand-seo/site-files/_index', ['sites' => $sites, 'files' => SiteFile::cases()]);
    }

    /**
     * One site's files.
     *
     * @param array<string, mixed>|null $posted what was posted, after a failed save
     * @param array<string, string>|null $errors security.txt's errors, by field
     */
    public function actionEdit(string $siteHandle, ?array $posted = null, ?array $errors = null): Response
    {
        $site = Craft::$app->getSites()->getSiteByHandle($siteHandle) ?? throw new NotFoundHttpException();
        $siteFiles = $this->siteFiles();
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

        return $this->asCpScreen()
            ->title(Craft::t('livehand-seo', 'Site files for {site}', ['site' => Craft::t('site', $site->getName())]))
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_SITE_FILES)
            ->crumbs(self::crumbs($siteFiles, $site))
            ->action('livehand-seo/site-files/save')
            ->redirectUrl('livehand/seo/site-files/' . $site->handle)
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

    /**
     * The site menu (sites that can have files), then LiveHand → Site files.
     *
     * @return list<array<string, mixed>>
     */
    private static function crumbs(SiteFiles $siteFiles, Site $site): array
    {
        $sites = array_filter(Craft::$app->getSites()->getAllSites(), static fn(Site $s): bool => $siteFiles->isAtHostRoot($s));
        $siteCrumb = SiteMenu::crumb($sites, $site, ['path' => static fn(Site $s): string => 'livehand/seo/site-files/' . $s->handle]);

        return array_values(array_filter([
            $siteCrumb,
            ['label' => Plugin::getInstance()->productName(), 'url' => UrlHelper::cpUrl(Plugin::NAV_URL)],
            ['label' => Craft::t('livehand-seo', 'Site files'), 'url' => UrlHelper::cpUrl('livehand/seo/site-files')],
        ]));
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $siteFiles = $this->siteFiles();
        $site = Craft::$app->getSites()->getSiteById((int)$this->request->getRequiredBodyParam('siteId'));
        if (!$site instanceof Site || !$siteFiles->isAtHostRoot($site)) {
            throw new BadRequestHttpException('Not a site at the root of a host.');
        }

        $posted = [];
        foreach (array_keys(self::TEXT_FILES) as $key) {
            $value = $this->request->getBodyParam($key, '');
            $posted[$key] = is_string($value) ? $value : '';
        }
        $postedSecurity = $this->request->getBodyParam('security');
        if (is_array($postedSecurity) && array_key_exists('expires', $postedSecurity)) {
            $postedSecurity['expires'] = $this->postedDate($postedSecurity['expires']);
        }
        $postedSecurity = is_array($postedSecurity) ? array_map(static fn(mixed $v): string => is_string($v) ? $v : '', $postedSecurity) : [];
        $security = SecurityTxt::fromInput($postedSecurity);
        $errors = $security->errors(new DateTimeImmutable(), $postedSecurity['expires'] ?? '');
        if ($errors !== []) {
            $errors = array_map(static fn(string $e): string => Craft::t('livehand-seo', $e), $errors);

            return $this->asFailure(
                Craft::t('livehand-seo', 'Couldn’t save security.txt.'),
                ['errors' => $errors],
                ['siteHandle' => $site->handle, 'posted' => $posted + ['security' => $postedSecurity], 'errors' => $errors],
            );
        }

        foreach (self::TEXT_FILES as $key => $file) {
            $siteFiles->save($site, $file, $posted[$key]);
        }
        $siteFiles->saveSecurity($site, $security);

        return $this->asSuccess(Craft::t('livehand-seo', 'Site files saved.'));
    }

    /**
     * The date field posts {date, locale, timezone}, the date as the user's
     * locale writes it. Returns it as Y-m-d, or as typed when it isn't a date
     * (so the error says "Not a date"), or '' when left empty.
     */
    private function postedDate(mixed $value): string
    {
        if (!is_array($value)) {
            return is_string($value) ? $value : '';
        }
        $typed = is_string($value['date'] ?? null) ? trim($value['date']) : '';
        if ($typed === '') {
            return '';
        }
        try {
            $date = DateTimeHelper::toDateTime($value);
            if ($date === false) {
                return $typed;
            }
            // toDateTime() hands back UTC; the day chosen is the day in the user's time zone.
            $zone = is_string($value['timezone'] ?? null) && $value['timezone'] !== '' ? $value['timezone'] : Craft::$app->getTimeZone();

            return $date->setTimezone(new DateTimeZone($zone))->format('Y-m-d');
        } catch (Throwable) {
            return $typed;
        }
    }

    private function siteFiles(): SiteFiles
    {
        return Plugin::getInstance()->getSiteFiles();
    }
}
