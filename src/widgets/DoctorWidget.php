<?php

namespace livehand\seo\widgets;

use Craft;
use craft\base\Widget;
use craft\web\View;
use livehand\seo\engine\Doctor\Verdict;
use livehand\seo\Feature;
use livehand\seo\helpers\FindingText;
use livehand\seo\Plugin;

/**
 * Dashboard widget: the Doctor's latest result, with what's broken or
 * has problems first, and a link to the full report.
 */
class DoctorWidget extends Widget
{
    /** How many URLs the widget names before "and N more". */
    public const SHOWN = 5;

    public static function displayName(): string
    {
        return Craft::t('livehand-seo', 'Doctor');
    }

    public static function icon(): ?string
    {
        return 'stethoscope';
    }

    public static function isSelectable(): bool
    {
        return parent::isSelectable() && self::canView();
    }

    protected static function allowMultipleInstances(): bool
    {
        return false;
    }

    public function getBodyHtml(): ?string
    {
        if (!self::canView()) {
            return Craft::t('livehand-seo', 'You don’t have permission to see the Doctor.');
        }

        $doctor = Plugin::getInstance()->getDoctor();
        $report = $doctor->current();

        return Craft::$app->getView()->renderTemplate('livehand-seo/_widgets/doctor', [
            'report' => $report,
            'items' => $report !== null ? self::needingAttention($report) : [],
            'running' => $doctor->isRunning(),
            'shown' => self::SHOWN,
        ], View::TEMPLATE_MODE_CP);
    }

    private static function canView(): bool
    {
        return Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_ISSUES)
            && Plugin::getInstance()->hasFeature(Feature::Doctor);
    }

    /**
     * Broken URLs, then ones with problems, each with its most serious
     * finding's label.
     *
     * @param array<string, mixed> $report
     * @return list<array{verdict: string, label: string, url: string, site: string, finding: string}>
     */
    private static function needingAttention(array $report): array
    {
        $items = [];
        foreach ($report['sites'] ?? [] as $site) {
            foreach ($site['targets'] ?? [] as $target) {
                if (($target['verdict'] ?? null) === Verdict::Ok->value || empty($target['findings'])) {
                    continue;
                }
                $findings = $target['findings'];
                usort($findings, static fn(array $a, array $b): int => self::rank($a['severity']) <=> self::rank($b['severity']));
                $items[] = [
                    'verdict' => (string)$target['verdict'],
                    'label' => (string)$target['label'],
                    'url' => (string)$target['url'],
                    'site' => (string)($site['name'] ?? ''),
                    'finding' => FindingText::label((string)$findings[0]['id']),
                ];
            }
        }
        usort($items, static fn(array $a, array $b): int => ($a['verdict'] === Verdict::Broken->value ? 0 : 1) <=> ($b['verdict'] === Verdict::Broken->value ? 0 : 1));

        return $items;
    }

    private static function rank(string $severity): int
    {
        return ['critical' => 0, 'warning' => 1, 'opportunity' => 2][$severity] ?? 3;
    }
}
