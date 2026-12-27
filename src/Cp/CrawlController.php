<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Feature;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Plugin;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use LiveHand\Seo\Engine\Crawl\BotAccess;
use LiveHand\Seo\Engine\Crawl\BotPurpose;
use LiveHand\Seo\Engine\Crawl\BotRegistry;
use LiveHand\Seo\Engine\Crawl\CrawlPolicy;
use LiveHand\Seo\Engine\Crawl\RobotsHeaderRule;
use LiveHand\Seo\Engine\Crawl\RobotsHeaderRules;
use LiveHand\Seo\Engine\Crawl\RobotsTxtLinter;
use LiveHand\Seo\Publishing\Rules;

final class CrawlController extends Screen
{
    public function index(?array $policy = null, ?string $extraRules = null, ?string $error = null)
    {
        Gate::authorize(Plugin::PERMISSION_SETTINGS);
        $crawl = app(Crawl::class);
        $policy = $policy !== null ? CrawlPolicy::fromArray($policy) : $crawl->policy();
        $extraRules ??= $crawl->extraRules();

        // What crawlers get in production: the web root file if there is
        // one (the web server serves it first), else ours.
        $physical = $crawl->physicalFile();
        $hosts = [];
        foreach ($crawl->hostSites() as $origin => $site) {
            $hosts[] = ['origin' => $origin, 'site' => $site, 'robotsTxt' => $crawl->robotsTxt($site, production: true)];
        }
        $served = $physical ?? ($hosts[0]['robotsTxt'] ?? '');

        $access = [];
        foreach (BotAccess::check($served, $policy) as $item) {
            $access[$item->bot->purpose->value][] = $item;
        }

        return $this->screen('crawlers',Text::t('Crawlers & AI'))->contentTemplate('livehand-seo/crawl/_index', [
            'policy' => $policy,
            'extraRules' => $extraRules,
            'error' => $error,
            'presets' => CrawlPolicy::presetNames(),
            'purposes' => [
                BotPurpose::AiSearch->value => BotRegistry::forPurpose(BotPurpose::AiSearch),
                BotPurpose::AiUserFetch->value => BotRegistry::forPurpose(BotPurpose::AiUserFetch),
                BotPurpose::AiTraining->value => BotRegistry::forPurpose(BotPurpose::AiTraining),
            ],
            'hosts' => $hosts,
            'access' => $access,
            'extraIssues' => RobotsTxtLinter::lint($extraRules, forEveryone: true),
            'physical' => $physical,
            'physicalIssues' => $physical !== null ? RobotsTxtLinter::lint($physical) : [],
            'hasTemplate' => is_file(resource_path('views/robots.txt.twig')),
            'enabled' => Plugin::settings()->robotsTxtEnabled,
            'blocksEverything' => $crawl->blocksEverything(),
            'environment' => app()->environment(),
            'registryVersion' => BotRegistry::VERSION,
            'robotsHeadersAvailable' => Feature::XRobotsTagRules->enabled(),
            'canChangeSettings' => \CraftCms\Cms\currentUser()?->isAdmin() && app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges,
            'readOnly' => !app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges,
        ]);
    }

    public function headers(?array $rows = null, ?array $errors = null)
    {
        Gate::authorize(Plugin::PERMISSION_SETTINGS);
        $rules = Rules::robots();

        return $this->screen('crawlers',Text::t('Robots headers'))->addCrumb(Text::t('Crawlers & AI'),'livehand/seo/crawlers')
            ->contentTemplate('livehand-seo/crawl/_headers', [
            'rows' => $rows ?? $rules->toArray(),
            'errors' => $errors ?? [],
            'nginx' => $rules->nginx(),
            'apache' => $rules->apache(),
            'directives' => RobotsHeaderRule::DIRECTIVES,
            'readOnly' => !app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges,
        ]);
    }

    public function saveHeaders()
    {
        Gate::authorize(Plugin::PERMISSION_SETTINGS);
        if (!app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges) {
            throw new AccessDeniedHttpException('Robots header rules can only be changed where admin changes are allowed.');
        }
        $posted = request()->input('rules');
        $posted = is_array($posted) ? array_values($posted) : [];
        $errors = RobotsHeaderRules::errors($posted);
        if ($errors !== []) {
            $translated = array_map(static fn(array $row): array => array_map(static fn(string $m): string => Text::t($m), $row), $errors);

            $message = Text::t('Couldn’t save the rules.');
            if (request()->expectsJson()) {
                return $this->asFailure($message, ['errors'=>$translated]);
            }
            $this->setFailFlash($message);
            return $this->headers(RobotsHeaderRules::rows($posted),$translated);
        }
        app(Crawl::class)->saveRobotsHeaders($posted);

        $message = Text::t('Robots header rules saved. Matching pages are being updated in the background.');
        return request()->expectsJson() ? $this->asSuccess($message)
            : $this->redirect('livehand/seo/crawlers/headers')->with('success', $message);
    }

    public function save()
    {
        Gate::authorize(Plugin::PERMISSION_SETTINGS);
        if (!app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges) {
            throw new AccessDeniedHttpException('The crawler policy can only be changed where admin changes are allowed.');
        }

        $flag = fn(string $name): bool => (bool)request()->input($name);
        $policy = new CrawlPolicy(
            aiSearch: $flag('aiSearch'),
            aiUserFetch: $flag('aiUserFetch'),
            aiTraining: $flag('aiTraining'),
            contentSignal: $flag('contentSignal'),
        );
        $extraRules = request()->input('extraRules');
        $extraRules = is_string($extraRules) ? $extraRules : '';

        if (mb_strlen($extraRules) > Crawl::EXTRA_RULES_MAX) {
            $error = Text::t('Additional rules can be at most {max} characters.', ['max' => Crawl::EXTRA_RULES_MAX]);

            return request()->expectsJson() ? $this->asFailure($error)
                : $this->index($policy->toArray(),$extraRules,$error);
        }

        app(Crawl::class)->save($policy, $extraRules);

        $message = Text::t('Crawler policy saved.');
        return request()->expectsJson() ? $this->asSuccess($message)
            : $this->redirect('livehand/seo/crawlers')->with('success', $message);
    }
}
