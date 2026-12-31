<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\User\Contracts\CraftUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use LiveHand\Seo\Engine\Doctor\HeadTags;
use LiveHand\Seo\Engine\Document\MainHeading;
use LiveHand\Seo\Engine\Document\PageOverrides;
use LiveHand\Seo\Engine\Document\Robots;
use LiveHand\Seo\Engine\Document\TemplateTags;
use LiveHand\Seo\Engine\Site\PagePath;
use LiveHand\Seo\Feature;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\currentUser;

/**
 * Notes the pages without an entry which somebody opens, what their templates say themselves,
 * and which of them aren't there any more (see PageList).
 *
 * A visit pays nothing for it. What's known about these pages is kept with what they share
 * (see TemplatePages), so one that's still the same is found without a query. Anything
 * else is written after the response.
 */
final class Visits
{
    private const PAGE = 'livehand.page';
    /** Many people can visit a new page at once. */
    private const SECONDS = 60;
    /** A page can be there on one visit and not on the next. */
    private const MISSING_SECONDS = 3600;

    /** What see() needs to know, from making the tags of this request's page. */
    public static function expect(string $path, SitePages $pages, string $siteName): void
    {
        request()->attributes->set(self::PAGE, ['path' => $path, 'pages' => $pages, 'siteName' => $siteName]);
    }

    /**
     * Looks at a page as its visitor gets it, before the site's own robots header rules are added.
     *
     * @param string $template The template it was made with
     * @param string $html The finished page, as it left the template
     */
    public static function see(Request $request, Response $response, string $template, string $html): void
    {
        $page = $request->attributes->get(self::PAGE);
        $end = stripos($html, '</head>');
        if (!$page || $end === false || $response->getStatusCode() !== 200 || !self::isPlain($request)) {
            return;
        }
        ['path' => $path, 'pages' => $pages, 'siteName' => $siteName] = $page;
        $template = mb_substr($template, 0, 255);
        $isKnown = $pages->isKnown($path);
        if (!$isKnown && (!$pages->hasRoomFor($template) || !PagePath::isPlain($path) || PagePath::isPersonal($path))) {
            return;
        }

        $site = app(Sites::class)->getCurrentSite();
        $url = TemplatePages::url($site, $path);
        $head = substr($html, 0, $end);
        // The tags which the template got from us aren't its own.
        $ours = (string)$request->attributes->get('livehand.tags');
        $changes = $request->attributes->get('livehand.overrides') ?? new PageOverrides();
        $isHidden = TemplateTags::hides($head, $ours) || $changes->hides($url) || self::isHiddenByHeader($response);
        if (!$isKnown && ($isHidden || self::isHiddenByRule($url))) {
            return;
        }
        $own = array_values(array_unique([
            ...$changes->names(), ...TemplateTags::in($head, $ours), ...($isHidden ? [TemplatePage::HIDDEN] : []),
        ]));
        $heading = $path === '' ? null : MainHeading::in($html, $siteName);
        if ($pages->isSame($path, TemplatePage::fingerprint($template, $heading, $own))) {
            return;
        }
        // A heading can be another one on every visit ("Good morning"), so it's noted once a day. People who are
        // signed in count apart, as they may get a page of their own.
        $siteId = (int)$site->id;
        $isAdmin = (bool)self::user()?->isAdmin();
        if (!$isAdmin && $pages->isFromToday($path) || !self::isFirst(self::user() ? 'signed-in' : 'anyone', $siteId, $path, self::SECONDS) || self::isMember()) {
            return;
        }
        Later::run("livehand-seo:visit:$siteId:$path", static fn () => PageList::note($siteId, $path, $template, $heading, $own));
    }

    /**
     * Somebody got "Page not found". At the address of a known page that's noted, until somebody
     * finds the page there again.
     *
     * Only for the address itself: "/Blog", "/blog/9" and "/blog?tag=x" can be missing while "/blog" is there.
     */
    public static function miss(Request $request, Response $response): void
    {
        if (!self::isPlain($request) || !Feature::TemplatePages->enabled()) {
            return;
        }
        $site = app(Sites::class)->getCurrentSite();
        $path = app(Sites::class)->getRequestPath($request, $site);
        Later::run('livehand-seo:missing', static function () use ($response, $site, $path): void {
            // Another listener can have answered it in the meantime.
            if ($response->getStatusCode() !== 404) {
                return;
            }
            $siteId = (int)$site->id;
            if (isset(SitePages::present($siteId)[$path]) && !self::isMember() && self::isFirst('missing', $siteId, $path, self::MISSING_SECONDS)) {
                PageList::miss($siteId, $path);
            }
        });
    }

    /**
     * The next visits of these pages count again.
     *
     * @param list<TemplatePage> $pages
     */
    public static function forget(array $pages): void
    {
        foreach ($pages as $page) {
            Cache::forget(self::key('anyone', $page->siteId, $page->uri));
            Cache::forget(self::key('signed-in', $page->siteId, $page->uri));
        }
    }

    /** Whether it shows what everyone sees at this address: not a preview, or what somebody searched for. */
    private static function isPlain(Request $request): bool
    {
        return $request->isMethod('GET') && $request->getQueryString() === null
            && !$request->isPreview() && $request->getToken() === null && $request->siteToken() === null;
    }

    /** Whether the template sends a header which keeps the page out of search. */
    private static function isHiddenByHeader(Response $response): bool
    {
        // Craft sends one with every page of a site which turns crawlers away: that says nothing about this page.
        return !Cms::config()->disallowRobots
            && HeadTags::blocksIndexing(HeadTags::headerRobotsRules(array_values(array_filter($response->headers->all('x-robots-tag')))));
    }

    /** Whether one of the site's robots header rules keeps it out. */
    private static function isHiddenByRule(string $url): bool
    {
        $robots = Rules::hasRobots() ? Rules::robots()->robotsFor(parse_url($url, PHP_URL_PATH) ?: '/', new Robots()) : null;

        return $robots !== null && !$robots[0]->index;
    }

    /**
     * Who's visiting. Craft asks for that on each of its own pages. A page of another route can be
     * made without asking: then everybody gets the same one, and it's too late to ask now.
     */
    private static function user(): ?CraftUser
    {
        return craftAuth()->hasUser() ? currentUser() : null;
    }

    /** Whether it's a member's own page, which can have their name in it. */
    private static function isMember(): bool
    {
        $user = self::user();

        return $user !== null && !$user->isAdmin() && !$user->can('accessCp');
    }

    /**
     * Whether this is the first time in so many seconds that something is done for a page. Always for an
     * admin: they may have just changed its template, and expect to see that. Only for pages which are
     * known or about to be: there's no end to addresses.
     */
    private static function isFirst(string $what, int $siteId, string $path, int $seconds): bool
    {
        return self::user()?->isAdmin() || Cache::add(self::key($what, $siteId, $path), 1, $seconds);
    }

    private static function key(string $what, int $siteId, string $path): string
    {
        return "livehand-seo:page-$what:$siteId:".sha1($path);
    }
}
