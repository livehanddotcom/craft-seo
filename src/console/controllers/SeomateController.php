<?php

namespace livehand\seo\console\controllers;

use Craft;
use craft\helpers\Console;
use livehand\seo\console\PluginImportController;
use livehand\seo\Feature;
use livehand\seo\Plugin;
use yii\console\ExitCode;

/**
 * Imports SEOMate's config (config/seomate.php) as SEO defaults.
 *
 *   php craft livehand-seo/seomate/import --dry-run   # what it would do
 *   php craft livehand-seo/seomate/import
 */
class SeomateController extends PluginImportController
{
    /**
     * Imports SEOMate: its field profiles become defaults that read the
     * same fields, its site name settings the title, and its sitemap
     * choices carry over. SEOMate keeps no values of its own, so there are
     * no page values to import.
     */
    public function actionImport(): int
    {
        $plugin = Plugin::getInstance();
        if (!$plugin->hasFeature(Feature::Importers)) {
            $this->stderr("Importers aren’t part of this edition.\n", Console::FG_RED);

            return ExitCode::UNAVAILABLE;
        }
        $import = $plugin->getSeomateImport();
        if (!$import->hasData()) {
            $this->stderr("No SEOMate config (config/seomate.php) was found.\n", Console::FG_RED);

            return ExitCode::NOINPUT;
        }
        if (!$this->dryRun && !Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $this->stderr("The import changes project config (defaults); run it where admin changes are allowed, then deploy.\n", Console::FG_RED);

            return ExitCode::NOPERM;
        }

        if ($this->dryRun) {
            $this->printDefaults($import->preview()['defaults'], 'SEOMate');
            $this->stdout("\nNothing was saved (dry run).\n");

            return ExitCode::OK;
        }

        $result = $import->run();
        $this->printDefaults($result['defaults'], 'SEOMate');
        foreach ($result['notes'] as $note) {
            $this->printNote($note);
        }
        $this->stdout("\nImported SEOMate’s config as SEO defaults.\n", Console::FG_GREEN);
        if ($import->seomateActive()) {
            $this->stdout("SEOMate is still installed. Remove the seomateMeta hook from your layout, check the pages, then uninstall it.\n", Console::FG_YELLOW);
        }

        return ExitCode::OK;
    }
}
