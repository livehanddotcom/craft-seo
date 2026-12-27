<?php

declare(strict_types=1);

namespace LiveHand\Seo\Commands;

use CraftCms\Cms\Config\GeneralConfig;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Import\SeomateImport;

final class ImportSeomate extends ImportCommand
{
    protected $signature = 'craft:livehand-seo/seomate/import {--dry-run} {--dryRun}';
    protected $description = 'Import SEO settings from '.SeomateImport::SOURCE_NAME;

    public function handle(): int
    {
        if (!Feature::Importers->enabled()) {
            $this->error("Importers aren’t part of this edition.\n");

            return 69;
        }
        $import = app(SeomateImport::class);
        if (!$import->hasData()) {
            $this->error("No SEOMate config (config/craft/seomate.php) was found.\n");

            return 66;
        }
        $dryRun = $this->option('dry-run') || $this->option('dryRun');
        if (!$dryRun && !app(GeneralConfig::class)->allowAdminChanges) {
            $this->error("The import changes project config (defaults); run it where admin changes are allowed, then deploy.\n");

            return 77;
        }

        if ($dryRun) {
            $this->printDefaults($import->preview()['defaults'], 'SEOMate');
            $this->stdout("\nNothing was saved (dry run).\n");

            return 0;
        }

        $result = $import->run();
        $this->printDefaults($result['defaults'], 'SEOMate');
        foreach ($result['notes'] as $note) {
            $this->printNote($note);
        }
        $this->stdout("\nImported SEOMate’s config as SEO defaults.\n");
        if ($import->seomateActive()) {
            $this->stdout("SEOMate is still installed. Remove the seomateMeta hook from your layout, check the pages, then uninstall it.\n");
        }

        return 0;
    }
}
