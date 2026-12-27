<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Site\Sites;
use LiveHand\Seo\Plugin;

final class SettingsTransferController extends Screen
{
    /** The uploaded file, between its preview and the import. */
    private const SESSION_KEY = 'livehandSeoSettingsImport';

    private function authorize(bool $write = false): void
    {
        abort_unless(request()->user()->isAdmin() && (!$write || app(GeneralConfig::class)->allowAdminChanges), 403);
    }

    public function index()
    {
        $this->authorize();
        $error = session('error');
        $export = app(SettingsTransfer::class)->export();

        return (new ScreenResponse())
            ->title(Text::t('Export or import settings'))
            ->selectedSubnavItem('seo-defaults')
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->addCrumb(Text::t('SEO defaults'), 'livehand/seo/defaults')
            ->contentTemplate('livehand-seo/transfer/_index', [
                'summary' => self::summary($export),
                'canImport' => app(GeneralConfig::class)->allowAdminChanges,
                'error' => $error,
                'maxMb' => SettingsTransfer::MAX_BYTES / 1_000_000,
            ]);
    }

    public function export()
    {
        $this->authorize();
        $host = parse_url((string)app(Sites::class)->getPrimarySite()->getBaseUrl(), PHP_URL_HOST) ?: 'site';
        $name = 'livehand-seo-settings-' . preg_replace('/[^a-z0-9.-]/i', '-', (string)$host) . '-' . date('Y-m-d') . '.json';

        return response(app(SettingsTransfer::class)->exportJson(), 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }

    /** Reads the uploaded file and shows what importing it would do. */
    public function upload()
    {
        $this->authorize(true);
        $upload = request()->file('file');
        if (!$upload instanceof \Illuminate\Http\UploadedFile || !$upload->isValid()) {
            return $this->failed(Text::t('Choose an export file to import.'));
        }
        if ($upload->getSize() > SettingsTransfer::MAX_BYTES) {
            return $this->failed(Text::t('The file is larger than {size} MB.', ['size' => SettingsTransfer::MAX_BYTES / 1_000_000]));
        }
        [$file, $error] = SettingsTransfer::parse((string)file_get_contents($upload->getRealPath()));
        if ($file === null) {
            return $this->failed((string)$error);
        }
        session()->put(self::SESSION_KEY, ['file' => $file, 'name' => $upload->getClientOriginalName()]);

        return $this->redirect('livehand/seo/transfer/preview');
    }

    public function preview()
    {
        $this->authorize(true);
        $stored = session()->get(self::SESSION_KEY);
        if (!is_array($stored) || !is_array($stored['file'] ?? null)) {
            return $this->redirect('livehand/seo/transfer');
        }
        $items = app(SettingsTransfer::class)->import($stored['file'], false);

        return $this->report($stored, $items, false);
    }

    public function run()
    {
        $this->authorize(true);
        $session = session();
        $stored = $session->get(self::SESSION_KEY);
        if (!is_array($stored) || !is_array($stored['file'] ?? null)) {
            return $this->redirect('livehand/seo/transfer');
        }
        $items = app(SettingsTransfer::class)->import($stored['file'], true);
        $session->forget(self::SESSION_KEY);
        $counts = SettingsTransfer::counts($items);
        $this->setSuccessFlash(Text::t('Imported: {added} added, {changed} changed. Pages are being updated in the background.', [
            'added' => $counts[SettingsTransfer::STATUS_ADD],
            'changed' => $counts[SettingsTransfer::STATUS_CHANGE],
        ]));

        return $this->report($stored, $items, true);
    }

    /**
     * @param array{file: array<string, mixed>, name?: string} $stored
     * @param list<array{area: string, target: string, status: string, notes: list<string>}> $items
     */
    private function report(array $stored, array $items, bool $done)
    {
        return (new ScreenResponse())
            ->title($done ? Text::t('Settings imported') : Text::t('Import settings'))
            ->selectedSubnavItem('seo-defaults')
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->addCrumb(Text::t('SEO defaults'), 'livehand/seo/defaults')
            ->addCrumb(Text::t('Export or import settings'), 'livehand/seo/transfer')
            ->contentTemplate('livehand-seo/transfer/_preview', [
                'items' => $items,
                'counts' => SettingsTransfer::counts($items),
                'done' => $done,
                'fileName' => (string)($stored['name'] ?? ''),
                'exportedAt' => self::exportedAt($stored['file']['exportedAt'] ?? null),
            ]);
    }

    private function failed(string $error)
    {
        $this->setFailFlash($error);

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
        $lines = [Text::t('Plugin settings')];
        $siteDefaults = count(array_filter($sites, fn($s) => isset($s['defaults'])));
        $typeDefaults = $count('entryTypes') + $count('categoryGroups') + $groups;
        if ($siteDefaults + $typeDefaults > 0) {
            $lines[] = Text::t('Defaults for {sites, plural, =1{# site} other{# sites}} and {types, plural, =1{# entry type or group} other{# entry types and groups}}', ['sites' => $siteDefaults, 'types' => $typeDefaults]);
        }
        if ($count('identities') > 0) {
            $lines[] = Text::t('{n, plural, =1{# identity} other{# identities}}', ['n' => $count('identities')]);
        }
        if (isset($export['crawl'])) {
            $lines[] = Text::t('Crawler and robots.txt rules');
        }
        if (isset($export['robotsHeaders'])) {
            $lines[] = Text::t('{n, plural, =1{# robots header rule} other{# robots header rules}}', ['n' => $count('robotsHeaders')]);
        }
        $llms = count(array_filter($sites, fn($s) => isset($s['llms'])));
        if ($llms > 0) {
            $lines[] = Text::t('llms.txt for {n, plural, =1{# site} other{# sites}}', ['n' => $llms]);
        }
        $custom = count(array_filter($sites, fn($s) => isset($s['sitemaps'])));
        if ($custom > 0 || isset($export['newsSitemap'])) {
            $lines[] = Text::t('Custom sitemap URLs and the Google News sitemap');
        }
        $files = array_sum(array_map(fn($s) => count($s['files'] ?? []), $sites));
        if ($files > 0) {
            $lines[] = Text::t('{n, plural, =1{# site file} other{# site files}}', ['n' => $files]);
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
