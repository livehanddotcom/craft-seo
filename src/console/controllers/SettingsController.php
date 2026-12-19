<?php

namespace livehand\seo\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use livehand\seo\Feature;
use livehand\seo\Plugin;
use livehand\seo\services\SettingsTransfer;
use yii\console\ExitCode;

/**
 * Exports and imports LiveHand SEO's settings, for starter kits and
 * moving a setup between projects (see SettingsTransfer).
 */
class SettingsController extends Controller
{
    /** Show what the import would do without saving anything. */
    public bool $dryRun = false;

    public function options($actionID): array
    {
        $options = parent::options($actionID);
        if ($actionID === 'import') {
            $options[] = 'dryRun';
        }

        return $options;
    }

    /**
     * Writes the settings export to a file, or prints it.
     *
     * @param string|null $file where to write it; printed when left out
     */
    public function actionExport(?string $file = null): int
    {
        if (!Plugin::getInstance()->hasFeature(Feature::SettingsTransfer)) {
            $this->stderr("Settings export isn't in this edition.\n", Console::FG_RED);

            return ExitCode::UNAVAILABLE;
        }
        $json = Plugin::getInstance()->getSettingsTransfer()->exportJson();
        if ($file === null) {
            $this->stdout($json);

            return ExitCode::OK;
        }
        if (file_put_contents($file, $json) === false) {
            $this->stderr("Couldn't write {$file}.\n", Console::FG_RED);

            return ExitCode::CANTCREAT;
        }
        $this->stdout("Settings exported to {$file}.\n", Console::FG_GREEN);

        return ExitCode::OK;
    }

    /**
     * Imports a settings export: what it has for a thing replaces what's set
     * here; what it doesn't mention stays. Exits with 1 when something was skipped.
     *
     * @param string $file the export file
     */
    public function actionImport(string $file): int
    {
        if (!Plugin::getInstance()->hasFeature(Feature::SettingsTransfer)) {
            $this->stderr("Settings import isn't in this edition.\n", Console::FG_RED);

            return ExitCode::UNAVAILABLE;
        }
        if (!$this->dryRun && !Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $this->stderr("Settings are stored in project config. Import where admin changes are allowed, then deploy (or use --dry-run).\n", Console::FG_RED);

            return ExitCode::NOPERM;
        }
        if (!is_file($file) || !is_readable($file)) {
            $this->stderr("No readable file at {$file}.\n", Console::FG_RED);

            return ExitCode::NOINPUT;
        }
        [$data, $error] = SettingsTransfer::parse((string)file_get_contents($file));
        if ($data === null) {
            $this->stderr($error . "\n", Console::FG_RED);

            return ExitCode::DATAERR;
        }

        $items = Plugin::getInstance()->getSettingsTransfer()->import($data, !$this->dryRun);
        $labels = $this->dryRun
            ? [SettingsTransfer::STATUS_ADD => 'will be added', SettingsTransfer::STATUS_CHANGE => 'will change', SettingsTransfer::STATUS_SAME => 'same', SettingsTransfer::STATUS_SKIP => 'skipped']
            : [SettingsTransfer::STATUS_ADD => 'added', SettingsTransfer::STATUS_CHANGE => 'changed', SettingsTransfer::STATUS_SAME => 'same', SettingsTransfer::STATUS_SKIP => 'skipped'];
        $colors = [SettingsTransfer::STATUS_ADD => Console::FG_GREEN, SettingsTransfer::STATUS_CHANGE => Console::FG_YELLOW, SettingsTransfer::STATUS_SAME => Console::FG_GREY, SettingsTransfer::STATUS_SKIP => Console::FG_RED];
        foreach ($items as $item) {
            $this->stdout(str_pad($labels[$item['status']], 14), $colors[$item['status']]);
            $this->stdout("{$item['area']}: {$item['target']}\n");
            foreach ($item['notes'] as $note) {
                $this->stdout("              {$note}\n", Console::FG_GREY);
            }
        }
        $counts = SettingsTransfer::counts($items);
        $this->stdout(sprintf("\n%d added, %d changed, %d already the same, %d skipped.%s\n",
            $counts[SettingsTransfer::STATUS_ADD], $counts[SettingsTransfer::STATUS_CHANGE], $counts[SettingsTransfer::STATUS_SAME], $counts[SettingsTransfer::STATUS_SKIP],
            $this->dryRun ? ' Nothing saved (--dry-run).' : ''));

        return $counts[SettingsTransfer::STATUS_SKIP] > 0 ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }
}
