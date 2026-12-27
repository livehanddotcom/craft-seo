<?php

declare(strict_types=1);

namespace LiveHand\Seo\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Redirects\RedirectChecks;
use LiveHand\Seo\Redirects\Redirects;
use LiveHand\Seo\Engine\Redirect\RedirectPath;
use LiveHand\Seo\Engine\Checks\Severity;
use LiveHand\Seo\Plugin;

final class CheckRedirects extends Command
{
    use CraftCommand;

    protected $signature = 'craft:livehand-seo/redirects/check';
    protected $description = 'Checks enabled redirects.';

    public function handle(): int
    {
        if (!Feature::Redirects->enabled()) {
            $this->error('Redirects aren’t included in this edition.');
            return 69;
        }
        $checks = app(RedirectChecks::class);
        if (!$checks->isChecking()) {
            $this->error("Redirect checks aren’t included in this edition.\n");

            return 69;
        }

        $report = $checks->report(true);
        $counts = RedirectChecks::counts($report);
        if ($counts === []) {
            $this->output->write($report['checked'] === 0 ? "No enabled redirects to check.\n" : "All {$report['checked']} enabled redirects pass every check.\n");

            return 0;
        }

        $redirects = app(Redirects::class);
        $failing = false;
        foreach ($counts as $code => $count) {
            $ids = RedirectChecks::idsWith($report, $code);
            $severity = '';
            foreach ($report['issues'][$ids[0]] as $issue) {
                if ($issue['code'] === $code) {
                    $severity = $issue['severity'];
                }
            }
            $serious = in_array($severity, [Severity::Critical->value, Severity::Warning->value], true);
            $failing = $failing || $serious;
            $this->output->write(sprintf("%s: %s (%d)\n", RedirectChecks::severityLabel($severity), RedirectChecks::label($code), $count));
            $this->output->write('  ' . RedirectChecks::description($code) . "\n");
            foreach (array_slice($ids, 0, 10) as $id) {
                $row = $redirects->getRow($id);
                if ($row !== null) {
                    $destination = (string)$row['destination'];
                    $to = match (true) {
                        (int)$row['statusCode'] === 410 => '410 Gone',
                        // 0 for a page which was deleted for good in Craft 5.
                        (bool)$row['elementId'] => "page #{$row['elementId']}",
                        RedirectPath::isAbsolute($destination) => $destination,
                        default => '/' . ltrim($destination, '/'),
                    };
                    $this->output->write("    /{$row['source']} → {$to}  (#{$id})\n");
                }
            }
            if ($count > 10) {
                $this->output->write('    …and ' . ($count - 10) . " more\n");
            }
        }
        $this->output->write(sprintf("%d of %d enabled redirects have issues. Fix them under %s → Redirects.\n", count($report['issues']), $report['checked'], Plugin::getInstance()->productName()));

        return $failing ? 1 : 0;
    }
}
