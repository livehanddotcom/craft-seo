<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use Closure;
use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\RequestedSite;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Translation\I18N;
use CraftCms\Cms\Twig\Twig;
use CraftCms\Cms\View\HtmlStack;
use CraftCms\Cms\View\TemplateCaches;
use CraftCms\Cms\View\TemplateGlobals;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Uri;

/**
 * Makes a page the way a logged-out visitor of its site gets it. A worker can make it, an editor in the
 * control panel, or a member who comes by first, and nothing of whoever it is may end up in what everyone
 * gets: not their account, their language, their time zone, the site they happen to be on, or a token,
 * which Craft adds to every address it makes.
 */
final class Visitor
{
    /** Craft makes these once for each request. They remember its site, user or address, or the scripts of its page. */
    private const REMEMBERS = [TemplateGlobals::class, TemplateCaches::class, HtmlStack::class, RequestedSite::class];

    /** The site whose visitor this already is */
    private static ?int $site = null;

    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public static function of(Site $site, Closure $work): mixed
    {
        if (self::$site === (int)$site->id) {
            return $work();
        }
        // If they don't exist yet, they still have to be made for the request as it is.
        $kept = [];
        foreach (self::REMEMBERS as $class) {
            $kept[$class] = app($class);
        }
        $twig = app(Twig::class);
        $twig->get(TemplateMode::Site);

        return self::guest(static fn () => app(I18N::class)->withLocale($site->getLanguage(), null, static function () use ($site, $twig, $kept, $work) {
            $sites = app(Sites::class);
            $templates = Cms::config()->templates;
            [$before, $current, $isCaching] = [self::$site, $sites->getCurrentSite(), $templates->enableCaching];
            try {
                self::$site = (int)$site->id;
                $sites->setCurrentSite($site);
                // Craft keeps what is in a {% cache %} tag for an address, and all our pages are made at the same one.
                $templates->enableCaching = false;
                foreach (self::REMEMBERS as $class) {
                    self::put($class, app()->build($class));
                }

                return $twig->with($twig->create(), TemplateMode::Site, $work);
            } finally {
                array_walk($kept, static fn (object $one, string $class) => self::put($class, $one));
                $templates->enableCaching = $isCaching;
                $sites->setCurrentSite($current);
                self::$site = $before;
            }
        }), $site);
    }

    /**
     * On no site in particular, for loading entries: their dates get the time zone of whoever loads them.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public static function guest(Closure $work, ?Site $site = null): mixed
    {
        return TemplateMode::with(TemplateMode::Site, static function () use ($work, $site) {
            [$request, $session] = [request(), app('session')];
            $user = $request->getUserResolver();
            self::put('request', self::request($request, $site));
            self::put('session', self::session());
            try {
                return LoggedOut::run(static fn () => Cms::withTimezone(Cms::systemTimezone(),
                    static fn () => app(AssetTransformers::class)->withImmediateTransforms($work)));
            } finally {
                self::put('session', $session);
                self::put('request', $request);
                // Laravel gives every request it gets to see its own.
                $request->setUserResolver($user);
            }
        });
    }

    /** A request with nothing of whoever sent the current one: no token, parameter or cookie. */
    private static function request(Request $current, ?Site $site): Request
    {
        $url = (string)$site?->getBaseUrl();
        // A host with special characters has to be written as browsers send it.
        $request = Request::create(Url::isAbsoluteUrl($url) ? (string)Uri::of($url) : $current->getSchemeAndHttpHost().'/');
        $request->attributes->set('isCpRequest', false);

        return $request;
    }

    /** An empty session, for a template which shows a message from it. */
    private static function session(): SessionManager
    {
        return new class(app()) extends SessionManager {
            public function getDefaultDriver(): string
            {
                return 'array';
            }
        };
    }

    private static function put(string $name, object $instance): void
    {
        app()->instance($name, $instance);
        Facade::clearResolvedInstance($name);
    }
}
