<?php

declare(strict_types=1);

namespace LiveHand\Seo;

use CraftCms\Cms\Dashboard\Widgets\Widget;
use LiveHand\Seo\Background\Doctor;
use LiveHand\Seo\Cp\FindingText;
use LiveHand\Seo\Cp\Text;
use LiveHand\Seo\Engine\Doctor\Verdict;
use CraftCms\Cms\View\TemplateMode;

final class DoctorWidget extends Widget
{
    public static function displayName(): string
    {
        return Text::t('Doctor');
    }

    public static function icon(): string
    {
        return 'stethoscope';
    }

    protected static function allowMultipleInstances(): bool
    {
        return false;
    }

    public static function isSelectable(): bool
    {
        return Feature::Doctor->enabled() && \Illuminate\Support\Facades\Gate::allows(Plugin::PERMISSION_ISSUES) && parent::isSelectable();
    }

    public function component(): ?string
    {
        return Feature::Doctor->enabled() && \Illuminate\Support\Facades\Gate::allows(Plugin::PERMISSION_ISSUES) ? 'craft:html-widget' : null;
    }

    public function props(): array
    {
        if (!Feature::Doctor->enabled() || !\Illuminate\Support\Facades\Gate::allows(Plugin::PERMISSION_ISSUES)) {
            return [];
        }

        $doctor = app(Doctor::class);
        $report = $doctor->current();
        return ['html' => \CraftCms\Cms\template('livehand-seo/_widgets/doctor', [
            'report' => $report, 'items' => $report ? self::needingAttention($report) : [],
            'running' => $doctor->isRunning(), 'shown' => 5,
        ], TemplateMode::Cp)];
    }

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
