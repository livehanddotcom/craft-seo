<?php

namespace livehand\seo\models;

use Craft;

use craft\base\Model;

/**
 * Plugin settings, stored in Project Config by Craft. Every value can also
 * be set in config/livehand-seo.php, which takes precedence.
 */
class Settings extends Model
{
    /** Insert tags before `</head>` unless the template outputs `{{ seo.head }}` itself. */
    public bool $autoInjectHead = true;

    public string $titleSeparator = '–';

    /**
     * Ask search engines to show large pictures with the pages' results
     * (max-image-preview:large). Google Discover needs it for its large
     * cards. Turned on when the plugin is installed (see
     * Plugin::startNewInstall()); off here, so that updating the plugin
     * doesn't change what an existing site says.
     */
    public bool $largeImagePreviews = false;

    /** Serve /sitemap.xml and its files. Turn off if the site has its own sitemap. */
    public bool $sitemapsEnabled = true;

    /** Output JSON-LD structured data. Turn off if the templates output their own. */
    public bool $structuredDataEnabled = true;

    /**
     * Describe the YouTube, Vimeo, Wistia and Loom videos and video files in
     * a page's content as VideoObjects. The video sites' details are fetched
     * in the background (see services\Videos), never while a page is viewed.
     */
    public bool $foundVideos = true;

    /** Serve /robots.txt from the crawler policy. Turn off if the site has its own. */
    public bool $robotsTxtEnabled = true;

    /** Serve /llms.txt for each site, under LiveHand → llms.txt. Turn off if the site has its own. */
    public bool $llmsTxtEnabled = true;

    /**
     * Also serve /llms-full.txt: the pages llms.txt lists, in full. Off until
     * someone turns it on, and made only from the fields chosen for it: it's
     * public, whatever a page's template hides (see services\FullText).
     */
    public bool $llmsFullTxt = false;

    /**
     * Serve a Markdown version of each page at its address plus `.md`, linked
     * from the page. Off until someone turns it on, and made only from the
     * fields chosen for it (see services\FullText).
     */
    public bool $markdownPages = false;

    /**
     * Also serve it at the page's own address to requests that prefer
     * text/markdown (their Accept header). Pages then vary by Accept: only
     * for sites whose caches and CDN respect that.
     */
    public bool $markdownAcceptHeader = false;

    /**
     * Send visitors on from addresses that have no page, using the redirects
     * under LiveHand → Redirects. Turn off if another plugin handles redirects.
     */
    public bool $redirectsEnabled = true;

    /** When a page's URL changes, redirect its old address to it. */
    public bool $autoRedirects = true;

    /**
     * Record addresses that end in a 404, under LiveHand → 404s. Stores the
     * address, hit counts, dates, the last referring page (without its query
     * string) and the last crawler's name; never IP addresses or user agents.
     */
    public bool $notFoundLog = true;

    /** Leave out requests from vulnerability scanners (/wp-login.php, /.env, …). */
    public bool $notFoundIgnoreProbes = true;

    /** Days without a hit after which a 404 is forgotten. */
    public int $notFoundRetentionDays = 90;

    /** The most 404s kept per install; the least recently seen go first. */
    public int $notFoundMaxRows = 10000;

    /**
     * Count requests from known crawlers and visits referred by AI
     * assistants, under LiveHand → AI traffic. Stores daily counts per
     * crawler, assistant and landing page; never IP addresses, user agents,
     * cookies or query strings.
     */
    public bool $aiTraffic = true;

    /**
     * Check search-engine crawler requests by reverse DNS, in the
     * background, and show which were real and which faked the crawler's
     * name. Needs aiTraffic. An address is kept only until it's checked;
     * after that, a keyed hash of it for a week.
     */
    public bool $verifyBots = true;

    /**
     * Outside production, serve noindex on every page and a robots.txt that
     * blocks every crawler, whatever the stored documents and policy say.
     */
    public bool $noindexNonProduction = true;

    /**
     * CRAFT_ENVIRONMENT values that count as production, in any case. If the environment
     * is not set at all, the site is treated as production, because wrongly
     * noindexing a live site is worse than an indexable staging site (which
     * the health check reports).
     *
     * @var string[]
     */
    public array $productionEnvironments = ['production', 'prod', 'live'];

    /**
     * Run the Doctor once a day, queued from the control panel when the
     * latest report is more than a day old. Turn off when cron runs
     * `php craft livehand-seo/doctor`, or if the server can't reach its own
     * address.
     */
    public bool $doctorDaily = true;

    /**
     * The IndexNow key, or an environment variable holding it ($INDEXNOW_KEY).
     * Blank turns IndexNow off. The key isn't secret: search engines read it
     * at /{key}.txt.
     */
    public string $indexNowKey = '';

    /**
     * The name the control panel shows in place of "LiveHand" (the nav
     * item, breadcrumbs, screen titles), for agencies. Blank keeps LiveHand.
     * The Plugin Store and Settings → Plugins still say LiveHand SEO.
     */
    public string $cpName = '';

    /**
     * hreflang x-default, per site group (by UID): the site whose pages are
     * the x-default (by UID), or "none" for no x-default link. A group not
     * listed: the primary site, if it's in the group.
     *
     * @var array<string, string>
     */
    public array $xDefaultSites = [];

    protected function defineRules(): array
    {
        return [
            [['autoInjectHead', 'largeImagePreviews', 'sitemapsEnabled', 'structuredDataEnabled', 'robotsTxtEnabled', 'llmsTxtEnabled', 'llmsFullTxt', 'markdownPages', 'markdownAcceptHeader', 'redirectsEnabled', 'autoRedirects', 'notFoundLog', 'notFoundIgnoreProbes', 'aiTraffic', 'verifyBots', 'noindexNonProduction', 'doctorDaily'], 'boolean'],
            [['titleSeparator'], 'string', 'max' => 10],
            [['notFoundRetentionDays'], 'integer', 'min' => 1, 'max' => 3650],
            [['notFoundMaxRows'], 'integer', 'min' => 100, 'max' => 1000000],
            [['productionEnvironments'], 'each', 'rule' => ['string']],
            [['indexNowKey', 'cpName'], 'trim'],
            [['cpName'], 'string', 'max' => 40],
            [['cpName'], 'match', 'pattern' => '/^[^\r\n<>]*$/', 'message' => Craft::t('livehand-seo', 'Use one line, without < or >.')],
            [['xDefaultSites'], function(string $attribute): void {
                $clean = [];
                foreach (is_array($this->$attribute) ? $this->$attribute : [] as $groupUid => $siteUid) {
                    $group = is_string($groupUid) ? Craft::$app->getSites()->getGroupByUid($groupUid) : null;
                    if ($group === null || !is_string($siteUid) || $siteUid === '') {
                        continue; // a group that's gone, or "the primary site"
                    }
                    $site = $siteUid === \livehand\seo\helpers\XDefault::NONE ? null : \livehand\seo\helpers\Sites::byUid($siteUid);
                    if ($siteUid !== \livehand\seo\helpers\XDefault::NONE && $site === null) {
                        continue; // a site that's gone: the primary site again
                    }
                    if ($site !== null && (int)$site->groupId !== (int)$group->id) {
                        $this->addError($attribute, Craft::t('livehand-seo', 'Choose a site from the same site group.'));
                        continue;
                    }
                    $clean[$groupUid] = $siteUid;
                }
                $this->$attribute = $clean;
            }],
            [['indexNowKey'], function(string $attribute): void {
                $value = $this->$attribute;
                if ($value !== '' && !str_starts_with($value, '$') && !\livehand\seo\engine\Sitemap\IndexNow::isValidKey($value)) {
                    $this->addError($attribute, \Craft::t('livehand-seo', 'Use 8 to 128 letters, digits and dashes, or an environment variable like $INDEXNOW_KEY.'));
                }
            }],
        ];
    }
}
