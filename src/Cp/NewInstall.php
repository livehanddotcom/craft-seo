<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use Closure;
use CraftCms\Cms\Plugin\Events\PluginInstalled;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Url;
use Illuminate\Http\Request;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\FailSafe;

/** What a site gets when it installs the plugin, and not from an update. */
final class NewInstall
{
    /** Marks the session of a person who has just installed the plugin. */
    private const SESSION_KEY = 'livehand-seo:installed';

    /**
     * Waits for the end of the install: Craft writes the plugin's place in
     * project config last, over anything saved during it. The plugin's own
     * listeners aren't there yet, since Craft doesn't boot a plugin in the
     * request that installs it.
     */
    public static function finish(Plugin $plugin): void
    {
        $isNew = FailSafe::run(static fn () => self::isNew($plugin), false);
        app('events')->listen(PluginInstalled::class, static function (PluginInstalled $event) use ($plugin, $isNew): void {
            // A long-lived worker keeps the listener of an earlier install.
            if ($event->plugin !== $plugin) {
                return;
            }
            if ($isNew) {
                FailSafe::run(static fn () => self::saveSettings($plugin));
            }
            FailSafe::run(static fn () => self::remember());
        });
    }

    /**
     * Whether project config doesn't know the plugin yet. If it does, the
     * install follows it (a deploy, a new copy of the site), and the settings
     * written there count. Asked before Craft adds the plugin: a site without
     * YAML files would find it there afterwards.
     */
    private static function isNew(Plugin $plugin): bool
    {
        $config = app(ProjectConfig::class);

        return !$config->isApplyingExternalChanges() && $config->get(self::path($plugin), true) === null;
    }

    /** Stores only what differs from the defaults. */
    private static function saveSettings(Plugin $plugin): void
    {
        $settings = ['largeImagePreviews' => true];
        app(ProjectConfig::class)->set(self::path($plugin).'.settings', $settings, "Settings of a new install of “{$plugin->handle}”");
        $plugin->setSettings($settings);
    }

    private static function path(Plugin $plugin): string
    {
        return ProjectConfig::PATH_PLUGINS.'.'.$plugin->handle;
    }

    private static function remember(): void
    {
        if (request()->isCpRequest() && request()->hasSession()) {
            session()->put(self::SESSION_KEY, true);
        }
    }

    /**
     * Shows a person who has just installed the plugin the way to its setup.
     * On the next page they open and not during the install: the Plugin Store's
     * installer makes another request first, and that would use up the message.
     * This is middleware, because Craft reads a page's messages before it
     * builds the navigation.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        FailSafe::run(static fn () => self::welcome($request));

        return $next($request);
    }

    private static function welcome(Request $request): void
    {
        // Pictures and scripts come through here too. They'd use up the message.
        $isPage = $request->isMethod('GET') && str_contains((string)$request->header('Accept'), 'text/html') && !$request->prefetch();
        if (!$isPage || !$request->hasSession() || !session()->pull(self::SESSION_KEY) || !app(Setup::class)->shouldOffer()) {
            return;
        }
        Flash::push(Flash::make('success', Text::t('{name} is installed.', ['name' => Plugin::getInstance()->productName()]), [
            'details' => Html::a(Text::t('Set it up'), Url::cpUrl('livehand/seo/setup')),
            'persist' => true,
        ]));
    }
}
