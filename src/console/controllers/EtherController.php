<?php

namespace livehand\seo\console\controllers;

use Craft;
use craft\helpers\Console;
use livehand\seo\console\PluginImportController;
use livehand\seo\Feature;
use livehand\seo\Plugin;
use yii\console\ExitCode;

/**
 * Imports SEO by Ether's settings and field values.
 *
 *   php craft livehand-seo/ether/import --dry-run   # what it would do
 *   php craft livehand-seo/ether/import
 *
 * Its redirects are imported separately:
 *   php craft livehand-seo/redirects/import ether
 */
class EtherController extends PluginImportController
{
    /**
     * Imports SEO by Ether: settings become SEO defaults, its sitemap
     * choices carry over, and each page's SEO by Ether field values its
     * SEO field values (filling only what's blank).
     */
    public function actionImport(): int
    {
        $plugin = Plugin::getInstance();
        if (!$plugin->hasFeature(Feature::Importers)) {
            $this->stderr("Importers aren’t part of this edition.\n", Console::FG_RED);

            return ExitCode::UNAVAILABLE;
        }
        $import = $plugin->getEtherImport();
        if (!$import->hasData()) {
            $this->stderr("No SEO by Ether settings or fields were found.\n", Console::FG_RED);

            return ExitCode::NOINPUT;
        }
        if (!$this->dryRun && !Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $this->stderr("The import changes project config (defaults, field layouts); run it where admin changes are allowed, then deploy.\n", Console::FG_RED);

            return ExitCode::NOPERM;
        }

        if ($this->dryRun) {
            $preview = $import->preview();
            $this->printDefaults($preview['defaults'], 'SEO by Ether');
            $this->stdout("\nSEO field\n", Console::BOLD);
            foreach ($preview['fields'] as $use) {
                $this->stdout("  SEO by Ether field “{$use['name']}” in: " . implode(', ', $use['layouts']) . "\n");
            }
            $target = $preview['target'];
            $this->stdout($target !== null
                ? "  LiveHand SEO field “{$target->name}” is added next to it where missing.\n"
                : "  A LiveHand SEO field is created and added next to it.\n");
            $pages = $preview['pages'];
            $this->stdout("\nPages\n", Console::BOLD);
            $this->stdout("  {$pages['withValues']} of {$pages['checked']} pages with an SEO by Ether field have values to import" . ($pages['checked'] >= $import::PREVIEW_PAGES ? ' (first ' . $import::PREVIEW_PAGES . ' checked)' : '') . ".\n");
            $this->printPageNotes($pages['notes']);
            $this->stdout("\nNothing was saved (dry run).\n");

            return ExitCode::OK;
        }

        $result = $import->run(function (int $done, int $total): void {
            Console::updateProgress($done, $total);
        });
        $this->printDefaults($result['defaults'], 'SEO by Ether');
        foreach ($result['notes'] as $note) {
            $this->printNote($note);
        }
        if ($result['layouts'] !== []) {
            $this->stdout("\nAdded the LiveHand SEO field to: " . implode(', ', $result['layouts']) . "\n");
        }
        $pages = $result['pages'];
        $this->stdout("\nPages: imported values into {$pages['saved']} of {$pages['withValues']} with SEO by Ether values.\n", Console::FG_GREEN);
        $this->printPageNotes($pages['notes']);
        if ($import->etherActive()) {
            $this->stdout("\nSEO by Ether is still installed. Remove its tags from your templates, check the pages, then uninstall it.\n", Console::FG_YELLOW);
        }

        return ExitCode::OK;
    }
}
