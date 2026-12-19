<?php

namespace livehand\seo\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use livehand\seo\engine\Doctor\Verdict;
use livehand\seo\Feature;
use livehand\seo\helpers\FindingText;
use livehand\seo\Plugin;
use livehand\seo\services\Doctor;
use yii\console\ExitCode;

/**
 * Checks the live site as a crawler fetches it, and stores the report
 * (shown under LiveHand → Doctor). Exits with 1 when something is broken,
 * so it can run after a deploy or nightly from cron.
 *
 *   php craft livehand-seo/doctor
 *   php craft livehand-seo/doctor --site=de --pages=20
 */
class DoctorController extends Controller
{
    public $defaultAction = 'index';

    /** Check one site, by handle. */
    public ?string $site = null;

    /** The most pages to check per site. */
    public int $pages = Doctor::DEFAULT_PAGES;

    public function options($actionID): array
    {
        return [...parent::options($actionID), 'site', 'pages'];
    }

    public function actionIndex(): int
    {
        $plugin = Plugin::getInstance();
        if (!$plugin->hasFeature(Feature::Doctor)) {
            $this->stderr("The Doctor isn’t included in this edition.\n", Console::FG_RED);

            return ExitCode::UNAVAILABLE;
        }

        $siteId = null;
        if ($this->site !== null) {
            $site = Craft::$app->getSites()->getSiteByHandle($this->site);
            if ($site === null) {
                $this->stderr("No site with the handle “{$this->site}”.\n", Console::FG_RED);

                return ExitCode::USAGE;
            }
            $siteId = (int)$site->id;
        }

        // Progress on one rewritten line, only in a terminal (not in cron mail or CI logs).
        $live = Console::streamSupportsAnsiColors(\STDOUT);
        $report = $plugin->getDoctor()->run($siteId, $this->pages, function(int $done, int $total, string $url) use ($live): void {
            if ($live) {
                $this->stdout(sprintf("\r%d/%d %s", $done + 1, $total, mb_strimwidth($url, 0, 70, '…')) . "\033[K");
            }
        }, Doctor::TRIGGER_CONSOLE);
        if ($live) {
            $this->stdout("\r\033[K");
        }
        if ($report === null) {
            $this->stderr("The Doctor is already running.\n", Console::FG_YELLOW);

            return ExitCode::TEMPFAIL;
        }

        foreach ($report['sites'] as $site) {
            $this->stdout("\n{$site['name']} ({$site['baseUrl']})\n", Console::BOLD);
            foreach ($site['targets'] as $target) {
                [$mark, $colour] = match ($target['verdict']) {
                    Verdict::Broken->value => ['✗', Console::FG_RED],
                    Verdict::Problem->value => ['!', Console::FG_YELLOW],
                    default => ['✓', Console::FG_GREEN],
                };
                $meta = array_filter([
                    $target['status'] !== null ? 'HTTP ' . $target['status'] : null,
                    $target['seconds'] !== null ? $target['seconds'] . ' s' : null,
                ]);
                $this->stdout("  {$mark} ", $colour);
                $this->stdout("{$target['label']}  {$target['url']}" . ($meta ? '  (' . implode(', ', $meta) . ')' : '') . "\n");
                foreach ($target['findings'] as $finding) {
                    $text = FindingText::present($finding);
                    $this->stdout("      {$text['label']}" . ($text['detail'] ? ": {$text['detail']}" : '') . "\n");
                }
            }
        }

        foreach ($report['skipped'] as $name) {
            $this->stdout("\nSkipped {$name}: its base URL isn’t a full URL.\n", Console::FG_YELLOW);
        }

        $counts = $report['counts'];
        $this->stdout(sprintf("\n%d OK, %d with problems, %d broken.\n", $counts['ok'], $counts['problem'], $counts['broken']));

        if ($counts['broken'] > 0) {
            return ExitCode::UNSPECIFIED_ERROR;
        }
        // Nothing checked is not a pass: a deploy gate mustn't go green on it.
        if ($report['skipped'] !== [] || array_sum($counts) === 0) {
            $this->stderr("Not every site was checked. Set each site’s base URL to a full URL (or an environment variable holding one) for the console.\n", Console::FG_YELLOW);

            return ExitCode::CONFIG;
        }

        return ExitCode::OK;
    }
}
