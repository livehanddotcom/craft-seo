<?php

declare(strict_types=1);

namespace LiveHand\Seo\Commands;

use CraftCms\Cms\Config\GeneralConfig;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Import\EtherImport;

final class ImportEther extends ImportCommand
{
    protected $signature = 'craft:livehand-seo/ether/import {--dry-run} {--dryRun}';
    protected $description = 'Import SEO settings from '.EtherImport::SOURCE_NAME;

    public function handle(): int
    {
        if (!Feature::Importers->enabled()) {
            $this->error("Importers aren’t part of this edition.\n");

            return 69;
        }
        $import = app(EtherImport::class);
        if (!$import->hasData()) {
            $this->error("No SEO by Ether settings or fields were found.\n");

            return 66;
        }
        $dryRun = $this->option('dry-run') || $this->option('dryRun');
        if (!$dryRun && !app(GeneralConfig::class)->allowAdminChanges) {
            $this->error("The import changes project config (defaults, field layouts); run it where admin changes are allowed, then deploy.\n");

            return 77;
        }

        if ($dryRun) {
            $preview = $import->preview();
            $this->printDefaults($preview['defaults'], 'SEO by Ether');
            $this->stdout("\nSEO field\n");
            foreach ($preview['fields'] as $use) {
                $this->stdout("  SEO by Ether field “{$use['name']}” in: " . implode(', ', $use['layouts']) . "\n");
            }
            $target = $preview['target'];
            $this->stdout($target !== null
                ? "  LiveHand SEO field “{$target->name}” is added next to it where missing.\n"
                : "  A LiveHand SEO field is created and added next to it.\n");
            $pages = $preview['pages'];
            $this->stdout("\nPages\n");
            $this->stdout("  {$pages['withValues']} of {$pages['checked']} pages with an SEO by Ether field have values to import" . ($pages['checked'] >= $import::PREVIEW_PAGES ? ' (first ' . $import::PREVIEW_PAGES . ' checked)' : '') . ".\n");
            $this->printPageNotes($pages['notes']);
            $this->stdout("\nNothing was saved (dry run).\n");

            return 0;
        }

        $result = $import->run();
        $this->printDefaults($result['defaults'], 'SEO by Ether');
        foreach ($result['notes'] as $note) {
            $this->printNote($note);
        }
        if ($result['layouts'] !== []) {
            $this->stdout("\nAdded the LiveHand SEO field to: " . implode(', ', $result['layouts']) . "\n");
        }
        $pages = $result['pages'];
        $this->stdout("\nPages: imported values into {$pages['saved']} of {$pages['withValues']} with SEO by Ether values.\n");
        $this->printPageNotes($pages['notes']);
        if ($import->etherActive()) {
            $this->stdout("\nSEO by Ether is still installed. Remove its tags from your templates, check the pages, then uninstall it.\n");
        }

        return 0;
    }
}
