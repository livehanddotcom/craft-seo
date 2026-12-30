<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Url;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use LiveHand\Seo\Engine\Checks\Finding;
use LiveHand\Seo\Engine\Crawl\SearchBlocks;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\Defaults;
use LiveHand\Seo\Publishing\Rules;

/**
 * Whether the settings of this site keep search engines away from it, and
 * which ones. The engine decides (SearchBlocks); this collects what it
 * needs from Craft, and says it in words with how to change it.
 */
final class SearchAccess
{
    /** Null when nothing here keeps search engines away. */
    public static function check(): ?Finding
    {
        $settings = Plugin::settings();
        $crawl = app(Crawl::class);
        $defaults = new Defaults();
        $sites = [];
        foreach (app(Sites::class)->getAllSites(false) as $site) {
            if ($site->hasUrls) {
                $sites[] = ['name' => $site->getName(), 'noindex' => ($defaults->getSiteDefaults($site->uid)['noindex'] ?? false) === true];
            }
        }
        $isOwnFile = $crawl->physicalFile() !== null;

        return SearchBlocks::find(
            environment: (string)app()->environment(),
            isProduction: self::isProduction(),
            hidesOthers: $settings->noindexNonProduction,
            cmsSetting: Cms::config()->disallowRobots,
            sites: $sites,
            // Without the plugin's own and a file, there's none, and all is allowed.
            robotsTxt: $isOwnFile || $settings->robotsTxtEnabled ? $crawl->servedRobotsTxt() : '',
            isOwnFile: $isOwnFile,
            headerRules: Rules::robots(),
        );
    }

    /** Whether this copy of the site is the public one. */
    public static function isProduction(): bool
    {
        return (bool)app()->environment(Plugin::settings()->productionEnvironments);
    }

    /**
     * The same for a template: see _search-access.twig.
     *
     * @return array{status: string, headline: string, reasons: list<array{text: string, fix: string, url: string|null}>}|null
     */
    public static function note(): ?array
    {
        $finding = self::check();

        return $finding === null ? null : [
            'status' => $finding->id === SearchBlocks::BLOCKED ? 'broken' : 'info',
            'headline' => self::headline($finding->id, $finding->data),
            'reasons' => self::reasons($finding->data),
        ];
    }

    /** @param array<string, mixed> $data a finding's */
    public static function headline(string $id, array $data): string
    {
        $causes = SearchBlocks::causes($data);

        return match (true) {
            $id === SearchBlocks::BLOCKED => Text::t('Search engines are kept away from this site.'),
            !($data['production'] ?? true) && array_intersect($causes, [SearchBlocks::ENVIRONMENT, SearchBlocks::CMS_SETTING]) !== [] => Text::t('This isn’t the public site, so search engines are kept away from it.'),
            in_array(SearchBlocks::SITE_DEFAULTS, $causes, true) && ($data['allSites'] ?? false) !== true => Text::t('Search engines are kept away from some of the sites here.'),
            default => Text::t('Not every search engine may show this site.'),
        };
    }

    /**
     * Each cause with how to change it, the first to deal with first.
     *
     * @param array<string, mixed> $data a finding's
     * @return list<array{text: string, fix: string, url: string|null}>
     */
    public static function reasons(array $data): array
    {
        $screen = static fn (string $name, string $permission): ?string => Route::has("livehand-seo.$name") && Gate::allows($permission)
            ? Url::cpUrl("livehand/seo/$name") : null;
        $crawlers = $screen('crawlers', Plugin::PERMISSION_SETTINGS);
        $defaults = $screen('defaults', Plugin::PERMISSION_DEFAULTS);
        $engines = str_replace(', ', ' & ', (string)($data['engines'] ?? ''));

        return array_map(static fn (string $cause): array => match ($cause) {
            SearchBlocks::ENVIRONMENT => [
                'text' => Text::t('Its environment is called “{environment}”, not production. So every page says noindex, and robots.txt turns all crawlers away.', ['environment' => (string)($data['environment'] ?? '')]),
                'fix' => Text::t('Is this the public site? Then set {setting} on the server, usually in its .env file.', ['setting' => 'APP_ENV='.(Plugin::settings()->productionEnvironments[0] ?? 'production')]),
                'url' => null,
            ],
            SearchBlocks::CMS_SETTING => [
                'text' => Text::t('Craft’s own setting {setting} is on. It adds noindex to everything the site sends.', ['setting' => 'disallowRobots']),
                'fix' => ($data['production'] ?? true) === true
                    ? Text::t('Set {setting} on the server, usually in its .env file, or change it in {file}.', ['setting' => 'CRAFT_DISALLOW_ROBOTS=false', 'file' => 'config/craft/general.php'])
                    : Text::t('The public site needs {setting}.', ['setting' => 'CRAFT_DISALLOW_ROBOTS=false']),
                'url' => null,
            ],
            SearchBlocks::HEADER_RULE => [
                'text' => Text::t('The robots header rule {pattern} adds noindex to the home page.', ['pattern' => (string)($data['pattern'] ?? '')]),
                'fix' => Text::t('Change the rule under Crawlers & AI.'),
                'url' => $crawlers,
            ],
            SearchBlocks::SITE_DEFAULTS => [
                'text' => ($data['allSites'] ?? false) === true
                    ? Text::t('The SEO defaults hide every page from search engines.')
                    : Text::t('Hidden by their SEO defaults: {sites}.', ['sites' => (string)($data['sites'] ?? '')]),
                'fix' => Text::t('Turn off “Hide from search engines” in the site’s SEO defaults when it’s ready to be found.'),
                'url' => $defaults,
            ],
            default => ($data['ownFile'] ?? false) === true ? [
                'text' => Text::t('The robots.txt file in the web folder keeps {engines} from the home page.', ['engines' => $engines]),
                'fix' => Text::t('Change or delete that file.'),
                'url' => null,
            ] : [
                'text' => Text::t('robots.txt keeps {engines} from the home page.', ['engines' => $engines]),
                'fix' => Text::t('Change the rules you added under Crawlers & AI.'),
                'url' => $crawlers,
            ],
        }, SearchBlocks::causes($data));
    }

    /**
     * The causes in one paragraph, for the Doctor's report and the console.
     *
     * @param array<string, mixed> $data a finding's
     */
    public static function text(array $data): string
    {
        return implode(' ', array_map(static fn (array $reason): string => "{$reason['text']} {$reason['fix']}", self::reasons($data)));
    }
}
