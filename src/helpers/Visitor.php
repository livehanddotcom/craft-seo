<?php

namespace livehand\seo\helpers;

use Closure;
use Craft;
use craft\helpers\App;
use craft\i18n\Locale;
use craft\models\Site;
use craft\services\TemplateCaches;
use craft\web\Request;
use craft\web\View;

/**
 * Makes a page the way a logged-out visitor of its site gets it. A queue
 * worker can make it, an editor in the control panel, or a member who comes
 * by first, and nothing of whoever it is may end up in what everyone gets:
 * not their account, their language, their time zone, the site they happen
 * to be on, or a token, which Craft adds to every address it makes.
 */
final class Visitor
{
    /** What a template can add to the page it's on. For each, Craft's view has a start…Buffer() and a clear…Buffer(). */
    private const ADDITIONS = ['Js', 'JsFile', 'JsImport', 'Script', 'Css', 'CssFile', 'Html', 'MetaTag', 'AssetBundle'];

    /** The site whose visitor this already is. */
    private static ?int $siteId = null;

    /** Whether that's whoever is looking at the page (see withPage()). */
    private static bool $isWithPage = false;

    /** @var array<string, Locale> by language: making one takes longer than all the rest */
    private static array $locales = [];

    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public static function of(Site $site, Closure $work): mixed
    {
        if (self::$siteId === (int)$site->id) {
            return $work();
        }

        $app = Craft::$app;
        $sites = $app->getSites();
        $view = $app->getView();
        $user = $app->getUser();
        $config = $app->getConfig()->getGeneral();
        [$siteBefore, $wasWithPage] = [self::$siteId, self::$isWithPage];
        [$current, $language, $timeZone] = [$sites->getCurrentSite(), $app->language, $app->getTimeZone()];
        [$identity, $mode, $isCaching] = [$user->getIdentity(), $view->getTemplateMode(), $config->enableTemplateCaching];
        $components = [];
        foreach (['locale', 'formattingLocale', 'formatter', 'templateCaches'] as $id) {
            $components[$id] = $app->get($id);
        }
        $view->setTemplateMode(View::TEMPLATE_MODE_SITE);
        $twig = $view->getTwig();
        $restoreRequest = self::cleanRequest();
        $restoreView = self::cleanView($view);

        try {
            self::$siteId = (int)$site->id;
            self::$isWithPage = false;
            $app->setTimeZone(self::systemTimeZone());
            $sites->setCurrentSite($site);
            $app->language = $site->language;
            $locale = self::$locales["{$site->language}|{$app->getTimeZone()}"] ??= $app->getI18n()->getLocaleById($site->language);
            $app->set('locale', $locale);
            $app->set('formattingLocale', $locale);
            $app->set('formatter', $locale->getFormatter());
            $user->setIdentity(null);
            // Craft keeps what's in a {% cache %} tag for an address, and a job makes many pages at the same one.
            $config->enableTemplateCaching = false;
            $app->set('templateCaches', new TemplateCaches());
            // Twig remembers the user, the site and its globals.
            $view->setTwig($view->createTwig());

            return $work();
        } finally {
            $restoreView();
            // Whatever ran in between can have left the view in another mode.
            $view->setTemplateMode(View::TEMPLATE_MODE_SITE);
            $view->setTwig($twig);
            $view->setTemplateMode($mode);
            $config->enableTemplateCaching = $isCaching;
            $user->setIdentity($identity);
            foreach ($components as $id => $component) {
                $app->set($id, $component);
            }
            $restoreRequest();
            $sites->setCurrentSite($current);
            $app->language = $language;
            $app->setTimeZone($timeZone);
            self::$siteId = $siteBefore;
            self::$isWithPage = $wasWithPage;
        }
    }

    /**
     * Makes the tags of the page this request shows as whoever is looking at
     * it, from the very texts the page shows. A template in a text then runs
     * once for both, and what it adds is on the page. A form plugin adds its
     * script only the first time it's asked: made twice, the tags would get
     * it, and the form on the page wouldn't work.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public static function withPage(Site $site, Closure $work): mixed
    {
        [$siteBefore, $wasWithPage] = [self::$siteId, self::$isWithPage];
        [self::$siteId, self::$isWithPage] = [(int)$site->id, true];
        try {
            return $work();
        } finally {
            [self::$siteId, self::$isWithPage] = [$siteBefore, $wasWithPage];
        }
    }

    /** Whether this site's texts are the ones the page shows (see withPage()). */
    public static function isWithPage(Site $site): bool
    {
        return self::$isWithPage && self::$siteId === (int)$site->id;
    }

    /** Whether such a visitor sent this request: what they see is what everyone gets. */
    public static function isHere(Site $site): bool
    {
        $app = Craft::$app;

        return !self::hasToken()
            && $app->getUser()->getIdentity() === null
            && (int)$app->getSites()->getCurrentSite()->id === (int)$site->id
            && $app->language === $site->language
            && $app->getTimeZone() === self::systemTimeZone();
    }

    /**
     * Whether Craft adds something to the addresses it makes that's only
     * for whoever sent this request.
     */
    public static function hasToken(): bool
    {
        $request = Craft::$app->getRequest();

        return $request instanceof Request && !$request->getIsPreview()
            && ($request->getSiteToken() !== null || $request->getToken() !== null);
    }

    /**
     * Craft shows dates in the control panel in the time zone of whoever is
     * logged in, if they chose one.
     */
    public static function systemTimeZone(): string
    {
        $timeZone = Craft::$app->getConfig()->getGeneral()->timezone ?? Craft::$app->getProjectConfig()->get('system.timeZone');
        $timeZone = is_string($timeZone) ? App::parseEnv($timeZone) : null;

        return is_string($timeZone) && $timeZone !== '' ? $timeZone : Craft::$app->getTimeZone();
    }

    /**
     * Craft's view remembers in which folder it found a template, and object
     * templates with the globals they were first used with, but not for which
     * site that was. And a script which a template adds would get on the page
     * that's being shown.
     *
     * @return Closure(): void gives it all back
     */
    private static function cleanView(View $view): Closure
    {
        // Nothing public makes it forget these.
        $swap = Closure::bind(static function(View $view, array $values): array {
            $before = [];
            foreach ($values as $name => $value) {
                if (property_exists(View::class, $name) && is_array($view->$name)) {
                    $before[$name] = $view->$name;
                    $view->$name = $value;
                }
            }

            return $before;
        }, null, View::class);
        $remembered = $swap($view, ['_templatePaths' => [], '_objectTemplates' => []]);
        foreach (self::ADDITIONS as $kind) {
            $view->{"start{$kind}Buffer"}();
        }

        return static function() use ($view, $swap, $remembered): void {
            $swap($view, $remembered);
            foreach (self::ADDITIONS as $kind) {
                $view->{"clear{$kind}Buffer"}();
            }
        };
    }

    /**
     * Takes away what makes this request see more than others do (a token),
     * and that it's one of the control panel. A preview stays one: it shows
     * unsaved changes, and nothing of it is kept.
     *
     * @return Closure(): void gives it all back
     */
    private static function cleanRequest(): Closure
    {
        $request = Craft::$app->getRequest();
        if (!$request instanceof Request) {
            return static function(): void {
            };
        }

        $config = Craft::$app->getConfig()->getGeneral();
        $isCpRequest = $request->getIsCpRequest();
        if (!self::hasToken()) {
            $request->setIsCpRequest(false);

            return static function() use ($request, $isCpRequest): void {
                $request->setIsCpRequest($isCpRequest);
            };
        }

        $params = $request->getQueryParams();
        $token = $request->getToken();
        $headers = $request->getHeaders();
        $siteToken = $headers->get('X-Craft-Site-Token');

        $request->setIsCpRequest(false);
        $request->setQueryParams(array_diff_key($params, [$config->siteToken => true, $config->tokenParam => true]));
        $request->setToken(null);
        $headers->remove('X-Craft-Site-Token');

        return static function() use ($request, $isCpRequest, $params, $token, $headers, $siteToken): void {
            $request->setIsCpRequest($isCpRequest);
            $request->setQueryParams($params);
            $request->setToken($token);
            if ($siteToken !== null) {
                $headers->set('X-Craft-Site-Token', $siteToken);
            }
        };
    }
}
