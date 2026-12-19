<?php

namespace livehand\seo\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use livehand\seo\engine\Import\RedirectCsv;
use livehand\seo\engine\Redirect\RedirectPath;
use livehand\seo\engine\Checks\Severity;
use livehand\seo\Feature;
use livehand\seo\Plugin;
use livehand\seo\services\RedirectChecks;
use livehand\seo\services\RedirectImports;
use yii\console\ExitCode;

/**
 * Imports and exports redirects.
 *
 *   php craft livehand-seo/redirects/import retour --dry-run
 *   php craft livehand-seo/redirects/import config
 *   php craft livehand-seo/redirects/import ether
 *   php craft livehand-seo/redirects/import path/to/redirects.csv
 *   php craft livehand-seo/redirects/export > redirects.csv
 *   php craft livehand-seo/redirects/check
 */
class RedirectsController extends Controller
{
    /** Show what would be imported without saving anything. */
    public bool $dryRun = false;

    public function options($actionID): array
    {
        $options = parent::options($actionID);
        if ($actionID === 'import') {
            $options[] = 'dryRun';
        }

        return $options;
    }

    /** The same edition checks as the control panel's Redirects screen. */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $plugin = Plugin::getInstance();
        if (!$plugin->hasFeature(Feature::Redirects)) {
            $this->stderr("Redirects aren’t included in this edition.\n", Console::FG_RED);

            return false;
        }
        if ($action->id === 'import' && !$plugin->hasFeature(Feature::Importers)) {
            $this->stderr("Importing isn’t included in this edition.\n", Console::FG_RED);

            return false;
        }

        return true;
    }

    /**
     * Imports redirects from Retour ("retour"), config/redirects.php
     * ("config"), SEO by Ether ("ether"), Dolphiq Redirect ("dolphiq"),
     * Redirect Manager ("venveo"), Sprout Redirects ("sprout"), Recranet's
     * Redirects ("recranet"), or a CSV file (its path).
     * Existing redirects are kept.
     */
    public function actionImport(string $from): int
    {
        $imports = Plugin::getInstance()->getRedirectImports();
        $csv = null;
        $source = match ($from) {
            RedirectImports::SOURCE_RETOUR, RedirectImports::SOURCE_CONFIG, RedirectImports::SOURCE_ETHER => $from,
            default => in_array($from, RedirectImports::pluginSources(), true) ? $from : RedirectImports::SOURCE_CSV,
        };
        $pluginName = RedirectImports::pluginName($source);
        if ($source === RedirectImports::SOURCE_CSV) {
            if (!is_file($from) || !is_readable($from)) {
                $this->stderr("No readable file at {$from}. Use “retour”, “config”, “ether”, “" . implode('”, “', RedirectImports::pluginSources()) . "” or a CSV file path.\n", Console::FG_RED);

                return ExitCode::NOINPUT;
            }
            if ((int)filesize($from) > RedirectCsv::MAX_BYTES) {
                $this->stderr("The file is larger than the " . (RedirectCsv::MAX_BYTES / 1_000_000) . " MB limit.\n", Console::FG_RED);

                return ExitCode::DATAERR;
            }
            $csv = (string)file_get_contents($from);
        } elseif ($source === RedirectImports::SOURCE_RETOUR && $imports->retourCount() === null) {
            $this->stderr("Retour’s redirects table wasn’t found in this database.\n", Console::FG_RED);

            return ExitCode::UNAVAILABLE;
        } elseif ($source === RedirectImports::SOURCE_ETHER && $imports->etherCount() === null) {
            $this->stderr("SEO by Ether’s redirects table wasn’t found in this database.\n", Console::FG_RED);

            return ExitCode::UNAVAILABLE;
        } elseif ($pluginName !== null && $imports->pluginCount($source) === null) {
            $this->stderr("No redirects table from {$pluginName} was found in this database.\n", Console::FG_RED);

            return ExitCode::UNAVAILABLE;
        }

        $plan = $imports->plan($imports->read($source, $csv));
        $count = count($plan->redirects);
        foreach ($plan->skippedByReason() as $reason => $items) {
            $this->stdout(sprintf("  skipped %d: %s\n", count($items), $reason), Console::FG_YELLOW);
            foreach (array_slice($items, 0, 5) as $item) {
                $this->stdout("      {$item->source}  ({$item->ref})\n");
            }
            if (count($items) > 5) {
                $this->stdout('      …and ' . (count($items) - 5) . " more\n");
            }
        }

        if ($this->dryRun) {
            $this->stdout("{$count} redirects would be imported, " . count($plan->skipped) . " skipped. Nothing was saved (--dry-run).\n", Console::FG_GREEN);

            return ExitCode::OK;
        }

        $saved = $imports->save($plan);
        $this->stdout("Imported {$saved} redirects, " . count($plan->skipped) . " skipped.\n", Console::FG_GREEN);
        if ($source === RedirectImports::SOURCE_RETOUR && $imports->retourActive()) {
            $this->stdout("Retour is still installed. Both plugins answer 404s; uninstall Retour once you’ve checked the redirects.\n", Console::FG_YELLOW);
        }
        if ($source === RedirectImports::SOURCE_ETHER && $imports->etherActive()) {
            $this->stdout("SEO by Ether is still installed. Both plugins answer 404s; uninstall it once you’ve checked the redirects.\n", Console::FG_YELLOW);
        }
        if ($pluginName !== null && $imports->pluginActive($source)) {
            $this->stdout("{$pluginName} is still installed. Both plugins answer 404s; uninstall it once you’ve checked the redirects.\n", Console::FG_YELLOW);
        }

        return ExitCode::OK;
    }

    /**
     * Checks every enabled redirect (loops, dead ends, chains…) and lists
     * the issues. Exits with 1 when a redirect is broken or has a problem,
     * so it can run in a deploy or CI step.
     */
    public function actionCheck(): int
    {
        $plugin = Plugin::getInstance();
        $checks = $plugin->getRedirectChecks();
        if (!$checks->isChecking()) {
            $this->stderr("Redirect checks aren’t included in this edition.\n", Console::FG_RED);

            return ExitCode::UNAVAILABLE;
        }

        $report = $checks->report(true);
        $counts = RedirectChecks::counts($report);
        if ($counts === []) {
            $this->stdout($report['checked'] === 0 ? "No enabled redirects to check.\n" : "All {$report['checked']} enabled redirects pass every check.\n", Console::FG_GREEN);

            return ExitCode::OK;
        }

        $redirects = $plugin->getRedirects();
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
            $this->stdout(sprintf("%s: %s (%d)\n", RedirectChecks::severityLabel($severity), RedirectChecks::label($code), $count), $serious ? Console::FG_RED : Console::FG_YELLOW);
            $this->stdout('  ' . RedirectChecks::description($code) . "\n");
            foreach (array_slice($ids, 0, 10) as $id) {
                $row = $redirects->getRow($id);
                if ($row !== null) {
                    $destination = (string)$row['destination'];
                    $to = match (true) {
                        (int)$row['statusCode'] === 410 => '410 Gone',
                        $row['elementId'] !== null => "page #{$row['elementId']}",
                        RedirectPath::isAbsolute($destination) => $destination,
                        default => '/' . ltrim($destination, '/'),
                    };
                    $this->stdout("    /{$row['source']} → {$to}  (#{$id})\n");
                }
            }
            if ($count > 10) {
                $this->stdout('    …and ' . ($count - 10) . " more\n");
            }
        }
        $this->stdout(sprintf("%d of %d enabled redirects have issues. Fix them under %s → Redirects.\n", count($report['issues']), $report['checked'], Plugin::getInstance()->productName()));

        return $failing ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    /** Writes every redirect as CSV to standard output. */
    public function actionExport(): int
    {
        $this->stdout(Plugin::getInstance()->getRedirectImports()->exportCsv());

        return ExitCode::OK;
    }
}
