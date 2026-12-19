<?php

namespace livehand\seo\controllers;

use Craft;
use craft\web\Controller;
use craft\web\UploadedFile;
use livehand\seo\Feature;
use livehand\seo\Plugin;
use livehand\seo\services\SettingsTransfer;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * LiveHand → SEO defaults → Export or import settings. Admins only: the
 * file covers every setting. Importing writes project config, so it needs
 * admin changes allowed; exporting doesn't.
 */
class SettingsTransferController extends Controller
{
    /** The uploaded file, between its preview and the import. */
    private const SESSION_KEY = 'livehandSeoSettingsImport';

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        if (!Plugin::getInstance()->hasFeature(Feature::SettingsTransfer)) {
            throw new NotFoundHttpException();
        }
        $this->requireAdmin(false);

        return true;
    }

    public function actionIndex(?string $error = null): Response
    {
        $export = Plugin::getInstance()->getSettingsTransfer()->export();

        return $this->asCpScreen()
            ->title(Craft::t('livehand-seo', 'Export or import settings'))
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_DEFAULTS)
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->addCrumb(Craft::t('livehand-seo', 'SEO defaults'), 'livehand/seo/defaults')
            ->contentTemplate('livehand-seo/transfer/_index', [
                'summary' => self::summary($export),
                'canImport' => Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
                'error' => $error,
                'maxMb' => SettingsTransfer::MAX_BYTES / 1_000_000,
            ]);
    }

    public function actionExport(): Response
    {
        $host = parse_url((string)Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), PHP_URL_HOST) ?: 'site';
        $name = 'livehand-seo-settings-' . preg_replace('/[^a-z0-9.-]/i', '-', (string)$host) . '-' . date('Y-m-d') . '.json';

        return $this->response->sendContentAsFile(Plugin::getInstance()->getSettingsTransfer()->exportJson(), $name, ['mimeType' => 'application/json']);
    }

    /** Reads the uploaded file and shows what importing it would do. */
    public function actionUpload(): ?Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(true);
        $upload = UploadedFile::getInstanceByName('file');
        if ($upload === null || $upload->getHasError()) {
            return $this->failed(Craft::t('livehand-seo', 'Choose an export file to import.'));
        }
        if ($upload->size > SettingsTransfer::MAX_BYTES) {
            return $this->failed(Craft::t('livehand-seo', 'The file is larger than {size} MB.', ['size' => SettingsTransfer::MAX_BYTES / 1_000_000]));
        }
        [$file, $error] = SettingsTransfer::parse((string)file_get_contents($upload->tempName));
        if ($file === null) {
            return $this->failed((string)$error);
        }
        Craft::$app->getSession()->set(self::SESSION_KEY, ['file' => $file, 'name' => $upload->name]);

        return $this->redirect('livehand/seo/transfer/preview');
    }

    public function actionPreview(): Response
    {
        $this->requireAdmin(true);
        $stored = Craft::$app->getSession()->get(self::SESSION_KEY);
        if (!is_array($stored) || !is_array($stored['file'] ?? null)) {
            return $this->redirect('livehand/seo/transfer');
        }
        $items = Plugin::getInstance()->getSettingsTransfer()->import($stored['file'], false);

        return $this->screen($stored, $items, false);
    }

    public function actionRun(): Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(true);
        $session = Craft::$app->getSession();
        $stored = $session->get(self::SESSION_KEY);
        if (!is_array($stored) || !is_array($stored['file'] ?? null)) {
            return $this->redirect('livehand/seo/transfer');
        }
        $items = Plugin::getInstance()->getSettingsTransfer()->import($stored['file'], true);
        $session->remove(self::SESSION_KEY);
        $counts = SettingsTransfer::counts($items);
        $session->setSuccess(Craft::t('livehand-seo', 'Imported: {added} added, {changed} changed. Pages are being updated in the background.', [
            'added' => $counts[SettingsTransfer::STATUS_ADD],
            'changed' => $counts[SettingsTransfer::STATUS_CHANGE],
        ]));

        return $this->screen($stored, $items, true);
    }

    /**
     * @param array{file: array<string, mixed>, name?: string} $stored
     * @param list<array{area: string, target: string, status: string, notes: list<string>}> $items
     */
    private function screen(array $stored, array $items, bool $done): Response
    {
        return $this->asCpScreen()
            ->title($done ? Craft::t('livehand-seo', 'Settings imported') : Craft::t('livehand-seo', 'Import settings'))
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_DEFAULTS)
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->addCrumb(Craft::t('livehand-seo', 'SEO defaults'), 'livehand/seo/defaults')
            ->addCrumb(Craft::t('livehand-seo', 'Export or import settings'), 'livehand/seo/transfer')
            ->contentTemplate('livehand-seo/transfer/_preview', [
                'items' => $items,
                'counts' => SettingsTransfer::counts($items),
                'done' => $done,
                'fileName' => (string)($stored['name'] ?? ''),
                'exportedAt' => self::exportedAt($stored['file']['exportedAt'] ?? null),
            ]);
    }

    private function failed(string $error): Response
    {
        Craft::$app->getSession()->setError($error);

        return $this->redirect('livehand/seo/transfer');
    }

    /**
     * What an export holds, as counts for the screen.
     *
     * @param array<string, mixed> $export
     * @return list<string>
     */
    private static function summary(array $export): array
    {
        $count = fn(string $key): int => is_array($export[$key] ?? null) ? count($export[$key]) : 0;
        $sites = is_array($export['sites'] ?? null) ? $export['sites'] : [];
        $groups = array_sum(array_map('count', is_array($export['groups'] ?? null) ? $export['groups'] : []));
        $lines = [Craft::t('livehand-seo', 'Plugin settings')];
        $siteDefaults = count(array_filter($sites, fn($s) => isset($s['defaults'])));
        $typeDefaults = $count('entryTypes') + $count('categoryGroups') + $groups;
        if ($siteDefaults + $typeDefaults > 0) {
            $lines[] = Craft::t('livehand-seo', 'Defaults for {sites, plural, =1{# site} other{# sites}} and {types, plural, =1{# entry type or group} other{# entry types and groups}}', ['sites' => $siteDefaults, 'types' => $typeDefaults]);
        }
        if ($count('identities') > 0) {
            $lines[] = Craft::t('livehand-seo', '{n, plural, =1{# identity} other{# identities}}', ['n' => $count('identities')]);
        }
        if (isset($export['crawl'])) {
            $lines[] = Craft::t('livehand-seo', 'Crawler and robots.txt rules');
        }
        if (isset($export['robotsHeaders'])) {
            $lines[] = Craft::t('livehand-seo', '{n, plural, =1{# robots header rule} other{# robots header rules}}', ['n' => $count('robotsHeaders')]);
        }
        $llms = count(array_filter($sites, fn($s) => isset($s['llms'])));
        if ($llms > 0) {
            $lines[] = Craft::t('livehand-seo', 'llms.txt for {n, plural, =1{# site} other{# sites}}', ['n' => $llms]);
        }
        $custom = count(array_filter($sites, fn($s) => isset($s['sitemaps'])));
        if ($custom > 0 || isset($export['newsSitemap'])) {
            $lines[] = Craft::t('livehand-seo', 'Custom sitemap URLs and the Google News sitemap');
        }
        $files = array_sum(array_map(fn($s) => count($s['files'] ?? []), $sites));
        if ($files > 0) {
            $lines[] = Craft::t('livehand-seo', '{n, plural, =1{# site file} other{# site files}}', ['n' => $files]);
        }

        return $lines;
    }

    /** When the file says it was exported; null when that can't be read (a hand-edited file). */
    private static function exportedAt(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat(DATE_ATOM, $value);

        return $date !== false ? $date : null;
    }
}
