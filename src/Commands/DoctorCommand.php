<?php

declare(strict_types=1);

namespace LiveHand\Seo\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use CraftCms\Cms\Site\Sites;
use LiveHand\Seo\Background\Doctor;
use LiveHand\Seo\Engine\Doctor\Verdict;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Cp\FindingText;
use LiveHand\Seo\Plugin;

final class DoctorCommand extends Command
{
    use CraftCommand;

    protected $signature = 'craft:livehand-seo/doctor {--site=} {--pages=}';
    protected $description = 'Checks the live site as a crawler fetches it.';

    public function handle(): int
    {
        $plugin = Plugin::getInstance();
        if (!$plugin->hasFeature(Feature::Doctor)) {
            $this->error("The Doctor isn’t included in this edition.\n");

            return 69;
        }

        $siteId = null;
        if (($handle = $this->option('site')) !== null) {
            $site = app(Sites::class)->getAllSites(true)->firstWhere('handle', $handle);
            if ($site === null) {
                $this->error("No site with the handle “{$handle}”.\n");

                return 64;
            }
            $siteId = (int)$site->id;
        }

        // Progress on one rewritten line, only in a terminal (not in cron mail or CI logs).
        $live = $this->output->isDecorated();
        $report = app(Doctor::class)->run($siteId, (int)($this->option('pages') ?? Doctor::DEFAULT_PAGES), function (int $done, int $total, string $url) use ($live): void {
            if ($live) {
                $this->output->write(sprintf("\r%d/%d %s", $done + 1, $total, mb_strimwidth($url, 0, 70, '…')) . "\033[K");
            }
        }, Doctor::TRIGGER_CONSOLE);
        if ($live) {
            $this->output->write("\r\033[K");
        }
        if ($report === null) {
            $this->error("The Doctor is already running.\n");

            return 75;
        }

        foreach ($report['sites'] as $site) {
            $this->output->write("\n{$site['name']} ({$site['baseUrl']})\n");
            foreach ($site['targets'] as $target) {
                $mark = match ($target['verdict']) {
                    Verdict::Broken->value => '✗',
                    Verdict::Problem->value => '!',
                    default => '✓',
                };
                $meta = array_filter([
                    $target['status'] !== null ? 'HTTP ' . $target['status'] : null,
                    $target['seconds'] !== null ? $target['seconds'] . ' s' : null,
                ]);
                $this->output->write("  {$mark} ");
                $this->output->write("{$target['label']}  {$target['url']}" . ($meta ? '  (' . implode(', ', $meta) . ')' : '') . "\n");
                foreach ($target['findings'] as $finding) {
                    $text = FindingText::present($finding);
                    $this->output->write("      {$text['label']}" . ($text['detail'] ? ": {$text['detail']}" : '') . "\n");
                }
            }
        }

        foreach ($report['skipped'] as $name) {
            $this->output->write("\nSkipped {$name}: its base URL isn’t a full URL.\n");
        }

        $counts = $report['counts'];
        $this->output->write(sprintf("\n%d OK, %d with problems, %d broken.\n", $counts['ok'], $counts['problem'], $counts['broken']));

        if ($counts['broken'] > 0) {
            return 1;
        }
        // Nothing checked is not a pass: a deploy gate mustn't go green on it.
        if ($report['skipped'] !== [] || array_sum($counts) === 0) {
            $this->error("Not every site was checked. Set each site’s base URL to a full URL (or an environment variable holding one) for the console.\n");

            return 78;
        }

        return 0;
    }
}
