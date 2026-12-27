<?php

declare(strict_types=1);

namespace LiveHand\Seo\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Cp\RedirectImports;

final class ExportRedirects extends Command
{
    use CraftCommand;

    protected $signature = 'craft:livehand-seo/redirects/export';
    protected $description = 'Writes every redirect as CSV to standard output.';

    public function handle(): int
    {
        if (!Feature::Redirects->enabled()) {
            $this->error('Redirects aren’t included in this edition.');
            return 69;
        }
        $this->output->write(app(RedirectImports::class)->exportCsv(), false, \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
        return 0;
    }
}
