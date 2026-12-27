<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Feature;
use CraftCms\Cms\Site\Data\Site;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Plugin;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use LiveHand\Seo\Engine\Llms\LlmsSettings;
use LiveHand\Seo\Engine\Llms\LlmsTxtLinter;
use LiveHand\Seo\Engine\Llms\LlmsTxtWriter;
use LiveHand\Seo\Engine\Llms\PageOrder;
use LiveHand\Seo\Engine\Analytics\RequestKind;
use LiveHand\Seo\Publishing\Llms;
use LiveHand\Seo\Publishing\Files;

final class LlmsController extends Screen
{
    public function index(?array $posted = null, ?array $errors = null)
    {
        Gate::authorize(Plugin::PERMISSION_SETTINGS);
        // Site settings, not content, so every site is offered, whatever the
        // person may edit.
        $handle = request()->query('site');
        $sites = app(\CraftCms\Cms\Site\Sites::class);
        $site = (is_string($handle) ? $sites->getSiteByHandle($handle) : null) ?? $sites->getPrimarySite();
        $llms = app(Llms::class);
        $settings = $posted !== null ? LlmsSettings::fromArray($posted) : $llms->settings($site);

        $groups = $llms->groups($site);
        $rows = [];
        foreach ($settings->arrange(array_keys($groups)) as $section) {
            $group = $groups[$section->key];
            $rows[$section->key] = [
                'name' => $group['name'],
                'countLabel' => Text::t('{count, plural, =1{# page} other{# pages}}', ['count' => $group['count']]),
                'include' => $section->include,
                'title' => $section->title,
                'description' => $section->description,
                'limit' => $section->limit,
                'order' => $section->order->value,
            ];
        }
        $links = [];
        foreach ($settings->links as $i => $link) {
            $links['row' . $i] = ['title' => $link->title, 'url' => $link->url, 'notes' => $link->notes];
        }

        $built = app(Files::class)->buildLlms($site, $settings);

        $menu = SiteMenu::crumb($sites->getAllSites()->all(),$site,['param'=>'site']);
        return $this->screen('llms-txt',Text::t('llms.txt'),$menu)->contentTemplate('livehand-seo/llms/_index', [
            'site' => $site,
            'settings' => $settings,
            'errors' => $errors ?? [],
            'sectionRows' => $rows,
            'linkRows' => $links,
            'orderOptions' => [
                ['value' => PageOrder::Auto->value, 'label' => Text::t('Automatic')],
                ['value' => PageOrder::Newest->value, 'label' => Text::t('Newest first')],
                ['value' => PageOrder::Title->value, 'label' => Text::t('By title')],
            ],
            'built' => $built,
            // How often known crawlers asked for it here (the evidence badge).
            'llmsRequests' => app(AiTraffic::class)->requestsOf(RequestKind::Llms, (int)$site->id),
            'served' => $settings->isCustom() ? LlmsTxtWriter::custom($settings->custom) : $built,
            'customIssues' => $settings->isCustom() ? LlmsTxtLinter::lint($settings->custom) : [],
            'homeDescription' => $llms->homeDescription($site),
            'url' => $site->hasUrls ? rtrim($site->getBaseUrl(), '/').'/llms.txt' : null,
            'enabled' => Plugin::settings()->llmsTxtEnabled,
            'physicalFile' => $llms->physicalFile($site),
            'hasTemplate' => is_file(resource_path('views/llms.txt.twig')),
            'canChangeSettings' => \CraftCms\Cms\currentUser()?->isAdmin() && app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges,
            'fullTextAvailable' => (Feature::MarkdownEndpoints->enabled() || Feature::LlmsFullTxt->enabled()) && \Illuminate\Support\Facades\Route::has('livehand-seo.full-text'),
            'readOnly' => !app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges,
        ]);
    }

    public function save()
    {
        Gate::authorize(Plugin::PERMISSION_SETTINGS);
        if (!app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges) {
            throw new AccessDeniedHttpException('llms.txt can only be changed where admin changes are allowed.');
        }
        $site = $this->site();

        $posted = $this->postedSettings();
        $settings = LlmsSettings::fromArray($posted);
        $errors = [];
        foreach ($settings->validate() as $field => [$message, $params]) {
            $errors[$field] = Text::t($message, $params);
        }
        if ($errors !== []) {
            $message = Text::t('Couldn’t save llms.txt.');
            if (request()->expectsJson()) {
                return $this->asFailure($message, ['errors'=>$errors]);
            }
            $this->setFailFlash($message);
            return $this->index($posted,$errors);
        }

        app(Llms::class)->save($site, $settings);

        $message = Text::t('llms.txt saved.');
        return request()->expectsJson() ? $this->asSuccess($message)
            : $this->redirect('livehand/seo/llms-txt?site='.$site->handle)->with('success', $message);
    }

    private function site(): Site
    {
        $siteId = (int)$this->required('siteId');
        $site = app(\CraftCms\Cms\Site\Sites::class)->getSiteById($siteId);
        if ($site === null) {
            throw new BadRequestHttpException('Unknown site.');
        }

        return $site;
    }

    private function postedSettings(): array
    {
        $text = fn(string $name): string => is_string($value = request()->input($name)) ? $value : '';

        $sections = [];
        $postedSections = request()->input('sections');
        foreach (is_array($postedSections) ? $postedSections : [] as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            $limit = $row['limit'] ?? '';
            $sections[] = [
                'key' => (string)$key,
                'include' => !empty($row['include']),
                'title' => is_string($row['title'] ?? null) ? $row['title'] : '',
                'description' => is_string($row['description'] ?? null) ? $row['description'] : '',
                // An emptied limit means the default; anything else is checked by validate().
                'limit' => is_string($limit) && trim($limit) !== '' ? (is_numeric(trim($limit)) ? (int)trim($limit) : 0) : null,
                'order' => is_string($row['order'] ?? null) ? $row['order'] : '',
            ];
        }

        $links = [];
        $postedLinks = request()->input('links');
        foreach (is_array($postedLinks) ? $postedLinks : [] as $row) {
            if (is_array($row)) {
                $links[] = array_map(static fn(mixed $v): string => is_string($v) ? $v : '', array_intersect_key($row, ['title' => 1, 'url' => 1, 'notes' => 1]));
            }
        }

        return [
            'mode' => request()->input('custom') ? LlmsSettings::MODE_CUSTOM : LlmsSettings::MODE_BUILT,
            'summary' => $text('summary'),
            'details' => $text('details'),
            'sections' => $sections,
            'linksTitle' => $text('linksTitle'),
            'links' => $links,
            'custom' => $text('customText'),
        ];
    }
}
