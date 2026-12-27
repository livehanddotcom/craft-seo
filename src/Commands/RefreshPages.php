<?php

declare(strict_types=1);

namespace LiveHand\Seo\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use CraftCms\Cms\Site\Sites;
use Illuminate\Bus\UniqueLock;
use LiveHand\Seo\Background\CheckPages;
use LiveHand\Seo\Background\SiteState;

final class RefreshPages extends Command
{
    use CraftCommand;

    protected $signature = 'craft:livehand-seo/pages/refresh {--site= : A site handle to refresh its group}';
    protected $description = 'Queue a check of every page, which updates the ones that changed.';

    public function handle(): int
    {
        $site = null;
        if (($handle = $this->option('site')) !== null) {
            $site = app(Sites::class)->getAllSites(true)->firstWhere('handle', $handle);
            if ($site === null) {
                $this->error("No site with the handle “{$handle}”.\n");

                return 64;
            }
        }
        // Clearing the queue leaves the mark that this job is waiting in it.
        app(UniqueLock::class)->release(new CheckPages());
        app(SiteState::class)->recover($site);
        $this->output->write("Queued the check. It updates every page that changed, and removes the ones that are gone.\n");

        return 0;
    }
}
