<?php

namespace livehand\seo\helpers;

use Craft;
use craft\helpers\UrlHelper;
use livehand\seo\engine\Checks\Finding;
use livehand\seo\engine\Crawl\SearchBlocks;
use livehand\seo\Plugin;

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
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $crawl = $plugin->getCrawl();
        $sites = [];
        foreach (Craft::$app->getSites()->getAllSites(false) as $site) {
            if ($site->hasUrls) {
                $sites[] = ['name' => $site->getName(), 'noindex' => ($plugin->getDefaults()->getSiteDefaults((string)$site->uid)['noindex'] ?? false) === true];
            }
        }
        $isOwnFile = $crawl->physicalFile() !== null;

        return SearchBlocks::find(
            environment: SiteContexts::environment(),
            isProduction: SiteContexts::isProduction(),
            hidesOthers: $settings->noindexNonProduction,
            cmsSetting: Craft::$app->getConfig()->getGeneral()->disallowRobots,
            sites: $sites,
            // Without the plugin's own and a file, there's none, and all is allowed.
            robotsTxt: $isOwnFile || $settings->robotsTxtEnabled ? $crawl->servedRobotsTxt() : '',
            isOwnFile: $isOwnFile,
            headerRules: $crawl->robotsHeaderRules(),
        );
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
            $id === SearchBlocks::BLOCKED => Craft::t('livehand-seo', 'Search engines are kept away from this site.'),
            !($data['production'] ?? true) && array_intersect($causes, [SearchBlocks::ENVIRONMENT, SearchBlocks::CMS_SETTING]) !== [] => Craft::t('livehand-seo', 'This isn’t the public site, so search engines are kept away from it.'),
            in_array(SearchBlocks::SITE_DEFAULTS, $causes, true) && ($data['allSites'] ?? false) !== true => Craft::t('livehand-seo', 'Search engines are kept away from some of the sites here.'),
            default => Craft::t('livehand-seo', 'Not every search engine may show this site.'),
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
        $user = Craft::$app->getRequest()->getIsConsoleRequest() ? null : Craft::$app->getUser();
        $crawlers = $user?->checkPermission(Plugin::PERMISSION_SETTINGS) ? UrlHelper::cpUrl('livehand/seo/crawlers') : null;
        $defaults = $user?->checkPermission(Plugin::PERMISSION_DEFAULTS) ? UrlHelper::cpUrl('livehand/seo/defaults') : null;
        $engines = str_replace(', ', ' & ', (string)($data['engines'] ?? ''));

        return array_map(static fn(string $cause): array => match ($cause) {
            SearchBlocks::ENVIRONMENT => [
                'text' => Craft::t('livehand-seo', 'Its environment is called “{environment}”, not production. So every page says noindex, and robots.txt turns all crawlers away.', ['environment' => (string)($data['environment'] ?? '')]),
                'fix' => Craft::t('livehand-seo', 'Is this the public site? Then set {setting} on the server, usually in its .env file.', ['setting' => 'CRAFT_ENVIRONMENT=' . (Plugin::getInstance()->getSettings()->productionEnvironments[0] ?? 'production')]),
                'url' => null,
            ],
            SearchBlocks::CMS_SETTING => [
                'text' => Craft::t('livehand-seo', 'Craft’s own setting {setting} is on. It adds noindex to everything the site sends.', ['setting' => 'disallowRobots']),
                'fix' => ($data['production'] ?? true) === true
                    ? Craft::t('livehand-seo', 'Set {setting} on the server, usually in its .env file, or change it in {file}.', ['setting' => 'CRAFT_DISALLOW_ROBOTS=false', 'file' => 'config/general.php'])
                    : Craft::t('livehand-seo', 'The public site needs {setting}.', ['setting' => 'CRAFT_DISALLOW_ROBOTS=false']),
                'url' => null,
            ],
            SearchBlocks::HEADER_RULE => [
                'text' => Craft::t('livehand-seo', 'The robots header rule {pattern} adds noindex to the home page.', ['pattern' => (string)($data['pattern'] ?? '')]),
                'fix' => Craft::t('livehand-seo', 'Change the rule under Crawlers & AI.'),
                'url' => $crawlers,
            ],
            SearchBlocks::SITE_DEFAULTS => [
                'text' => ($data['allSites'] ?? false) === true
                    ? Craft::t('livehand-seo', 'The SEO defaults hide every page from search engines.')
                    : Craft::t('livehand-seo', 'Hidden by their SEO defaults: {sites}.', ['sites' => (string)($data['sites'] ?? '')]),
                'fix' => Craft::t('livehand-seo', 'Turn off “Hide from search engines” in the site’s SEO defaults when it’s ready to be found.'),
                'url' => $defaults,
            ],
            default => ($data['ownFile'] ?? false) === true ? [
                'text' => Craft::t('livehand-seo', 'The robots.txt file in the web folder keeps {engines} from the home page.', ['engines' => $engines]),
                'fix' => Craft::t('livehand-seo', 'Change or delete that file.'),
                'url' => null,
            ] : [
                'text' => Craft::t('livehand-seo', 'robots.txt keeps {engines} from the home page.', ['engines' => $engines]),
                'fix' => Craft::t('livehand-seo', 'Change the rules you added under Crawlers & AI.'),
                'url' => $crawlers,
            ],
        }, SearchBlocks::causes($data));
    }

    /** The causes in one paragraph, for the Doctor's report and the console. */
    public static function text(array $data): string
    {
        return implode(' ', array_map(static fn(array $reason): string => "{$reason['text']} {$reason['fix']}", self::reasons($data)));
    }
}
