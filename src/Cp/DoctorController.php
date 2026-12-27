<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Background\Doctor;
use LiveHand\Seo\Plugin;

final class DoctorController extends Screen
{
    public function index(Doctor $doctor)
    {
        Gate::authorize(Plugin::PERMISSION_ISSUES);
        $report = $doctor->latest();
        if ($report !== null) {
            $report['sites'] = array_map(static function (array $site): array {
                $site['targets'] = array_map(static function (array $target) use ($site): array {
                    $target['findings'] = array_map([FindingText::class, 'present'], $target['findings'] ?? []);
                    $element = isset($target['elementId']) ? app(\CraftCms\Cms\Element\Elements::class)->getElementById((int)$target['elementId'], null, (int)$site['siteId']) : null;
                    $target['editUrl'] = $element && $element->canView(\CraftCms\Cms\currentUserElement()) ? $element->getCpEditUrl() : null;

                    return $target;
                }, $site['targets'] ?? []);

                return $site;
            }, $report['sites'] ?? []);
        }

        return $this->screen('doctor', Text::t('Doctor'))->contentTemplate('livehand-seo/doctor/_index', [
            'report' => $report,
            'running' => $doctor->isRunning(),
            'queueWarning' => $doctor->queueWarning(),
            'schedulerWarning' => $doctor->schedulerWarning(),
            // Server setup that makes verified-crawler checks unreliable (AI traffic points here).
            'proxyNotes' => Plugin::getInstance()->hasFeature(\LiveHand\Seo\Feature::VerifiedBotLog) && app(BotVerification::class)->isEnabled()
                ? app(BotVerification::class)->proxyNotes() : [],
        ]);
    }

    public function run(Doctor $doctor)
    {
        Gate::authorize(Plugin::PERMISSION_ISSUES);
        if ($doctor->start()) {
            $this->setSuccessFlash(Text::t('Checking the live site…'));
        } else {
            $this->setFailFlash(Text::t('A check is already running.'));
        }
        return $this->redirect(request()->boolean('setup') ? 'livehand/seo/setup/doctor' : 'livehand/seo/doctor');
    }

    public function status(Doctor $doctor)
    {
        Gate::authorize(Plugin::PERMISSION_ISSUES);
        return response()->json(['running' => $doctor->isRunning()]);
    }
}
