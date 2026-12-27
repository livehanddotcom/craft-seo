<?php

declare(strict_types=1);

namespace LiveHand\Seo\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use LiveHand\Seo\Cp\RedirectImports;
use LiveHand\Seo\Engine\Import\RedirectCsv;
use LiveHand\Seo\Feature;

final class ImportRedirects extends Command
{
    use CraftCommand;

    protected $signature = 'craft:livehand-seo/redirects/import {from} {--dry-run} {--dryRun}';
    protected $description = 'Import redirects from a plugin, Craft configuration, CSV or plain text.';

    public function handle(): int
    {
        if (!Feature::Redirects->enabled()) {
            $this->error('Redirects aren’t included in this edition.');
            return 69;
        }
        if (!Feature::Importers->enabled()) {
            $this->error('Importing isn’t included in this edition.');
            return 69;
        }
        $from = $this->argument('from');
        $imports = app(RedirectImports::class);
        $csv = null;
        $name = RedirectImports::named()[$from] ?? null;
        $source = $name === null ? RedirectImports::SOURCE_CSV : $from;
        if ($source === RedirectImports::SOURCE_CSV) {
            if (!is_file($from) || !is_readable($from)) {
                $this->error("No readable file at {$from}.");
                return 66;
            }
            if ((int)filesize($from) > RedirectCsv::MAX_BYTES) {
                $this->error("The file is larger than the " . (RedirectCsv::MAX_BYTES / 1_000_000) . " MB limit.");
                return 65;
            }
            $csv = (string)file_get_contents($from);
        } elseif ($imports->sourceCount($source) === null) {
            $this->error("No redirects table from {$name} was found in this database.");
            return 69;
        }
        $plan = $imports->plan($imports->read($source, $csv));
        $count = count($plan->redirects);
        foreach ($plan->skippedByReason() as $reason => $items) {
            $this->output->write(sprintf("  skipped %d: %s\n", count($items), $reason));
            foreach (array_slice($items, 0, 5) as $item) {
                $this->output->write("      {$item->source}  ({$item->ref})\n");
            }
            if (count($items) > 5) {
                $this->output->write('      …and ' . (count($items) - 5) . " more\n");
            }
        }

        if ($this->option('dry-run') || $this->option('dryRun')) {
            $this->output->write("{$count} redirects would be imported, " . count($plan->skipped) . " skipped. Nothing was saved (--dry-run).\n");

            return 0;
        }

        $saved = $imports->save($plan);
        $this->output->write("Imported {$saved} redirects, " . count($plan->skipped) . " skipped.\n");
        return 0;
    }
}
