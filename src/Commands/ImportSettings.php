<?php

declare(strict_types=1);

namespace LiveHand\Seo\Commands;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use LiveHand\Seo\Cp\SettingsTransfer;
use LiveHand\Seo\Feature;

final class ImportSettings extends Command
{
    use CraftCommand;

    protected $signature = 'craft:livehand-seo/settings/import {file} {--dry-run} {--dryRun}';
    protected $description = 'Import LiveHand SEO settings.';

    public function handle(): int
    {
        $file = $this->argument('file');
        $dryRun = $this->option('dry-run') || $this->option('dryRun');
        if (!Feature::SettingsTransfer->enabled()) {
            $this->error("Settings import isn't in this edition.\n");

            return 69;
        }
        if (!$dryRun && !app(GeneralConfig::class)->allowAdminChanges) {
            $this->error("Settings are stored in project config. Import where admin changes are allowed, then deploy (or use --dry-run).\n");

            return 77;
        }
        if (!is_file($file) || !is_readable($file)) {
            $this->error("No readable file at {$file}.\n");

            return 66;
        }
        [$data, $error] = SettingsTransfer::parse((string)file_get_contents($file));
        if ($data === null) {
            $this->error($error . "\n");

            return 65;
        }

        $items = app(SettingsTransfer::class)->import($data, !$dryRun);
        $labels = $dryRun
            ? [SettingsTransfer::STATUS_ADD => 'will be added', SettingsTransfer::STATUS_CHANGE => 'will change', SettingsTransfer::STATUS_SAME => 'same', SettingsTransfer::STATUS_SKIP => 'skipped']
            : [SettingsTransfer::STATUS_ADD => 'added', SettingsTransfer::STATUS_CHANGE => 'changed', SettingsTransfer::STATUS_SAME => 'same', SettingsTransfer::STATUS_SKIP => 'skipped'];
        foreach ($items as $item) {
            $this->output->write(str_pad($labels[$item['status']], 14));
            $this->output->write("{$item['area']}: {$item['target']}\n");
            foreach ($item['notes'] as $note) {
                $this->output->write("              {$note}\n");
            }
        }
        $counts = SettingsTransfer::counts($items);
        $this->output->write(sprintf("\n%d added, %d changed, %d already the same, %d skipped.%s\n",
            $counts[SettingsTransfer::STATUS_ADD], $counts[SettingsTransfer::STATUS_CHANGE], $counts[SettingsTransfer::STATUS_SAME], $counts[SettingsTransfer::STATUS_SKIP],
            $dryRun ? ' Nothing saved (--dry-run).' : ''));

        return $counts[SettingsTransfer::STATUS_SKIP] > 0 ? 1 : 0;
    }
}
