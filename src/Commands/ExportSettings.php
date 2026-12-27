<?php

declare(strict_types=1);

namespace LiveHand\Seo\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use LiveHand\Seo\Cp\SettingsTransfer;
use LiveHand\Seo\Feature;

final class ExportSettings extends Command
{
    use CraftCommand;

    protected $signature = 'craft:livehand-seo/settings/export {file?}';
    protected $description = 'Export LiveHand SEO settings.';

    public function handle(): int
    {
        $file = $this->argument('file');
        if (!Feature::SettingsTransfer->enabled()) {
            $this->error("Settings export isn't in this edition.\n");

            return 69;
        }
        $json = app(SettingsTransfer::class)->exportJson();
        if ($file === null) {
            $this->output->write($json, false, \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);

            return 0;
        }
        if (file_put_contents($file, $json) === false) {
            $this->error("Couldn't write {$file}.\n");

            return 73;
        }
        $this->output->write("Settings exported to {$file}.\n");

        return 0;
    }
}
