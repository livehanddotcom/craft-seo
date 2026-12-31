<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Background\Doctor;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\PageList;

final class DoctorController extends Screen
{
    public function index(Doctor $doctor)
    {
        Gate::authorize(Plugin::PERMISSION_ISSUES);
        $access = SearchAccess::note();
        $latest = $doctor->latest();
        $report = $latest !== null && Doctor::isAboutThisCopy($latest) ? $latest : null;
        if ($report !== null) {
            $report['sites'] = array_map(static function (array $site) use ($access): array {
                $site['targets'] = array_map(static function (array $target) use ($site, $access): array {
                    $target['findings'] = array_map([FindingText::class, 'present'], $target['findings'] ?? []);
                    if ($access !== null && ($target['kind'] ?? null) === Doctor::KIND_SEARCH) {
                        // Said at the top of the screen, as it is now.
                        $target['findings'] = array_map(static fn (array $finding): array => ['detail' => null] + $finding, $target['findings']);
                    }
                    $target['editUrl'] = self::editUrl($target, (int)$site['siteId']);

                    return $target;
                }, $site['targets'] ?? []);

                return $site;
            }, $report['sites'] ?? []);
        }

        return $this->screen(Text::t('Doctor'))->contentTemplate('livehand-seo/doctor/_index', [
            'access' => $access,
            'report' => $report,
            // The database came from another copy of the site, with that copy's report.
            'otherCopy' => $latest !== null && $report === null ? [
                'url' => $latest['sites'][0]['baseUrl'] ?? '',
                'dateFinished' => $latest['dateFinished'] ?? null,
            ] : null,
            'running' => $doctor->isRunning(),
            'queueWarning' => $doctor->queueWarning(),
            'schedulerWarning' => $doctor->schedulerWarning(),
            // Server setup that makes verified-crawler checks unreliable (AI traffic points here).
            'proxyNotes' => Plugin::getInstance()->hasFeature(\LiveHand\Seo\Feature::VerifiedBotLog) && app(BotVerification::class)->isEnabled()
                ? app(BotVerification::class)->proxyNotes() : [],
        ]);
    }

    /**
     * Where a checked page is edited, for who may.
     *
     * @param array<string,mixed> $target
     */
    private static function editUrl(array $target, int $siteId): ?string
    {
        if (isset($target['pageId'])) {
            $page = Gate::allows(Plugin::PERMISSION_PAGES) ? PageList::get((int)$target['pageId']) : null;

            return $page ? PageList::editUrl($page) : null;
        }
        $element = isset($target['elementId']) ? app(\CraftCms\Cms\Element\Elements::class)->getElementById((int)$target['elementId'], null, $siteId) : null;

        return $element?->canView(\CraftCms\Cms\currentUserElement()) ? $element->getCpEditUrl() : null;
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
