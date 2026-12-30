<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\ProjectConfig\Events\ConfigEvent;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Shared\Models\Info;
use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use LiveHand\Seo\Background\CheckPages;
use LiveHand\Seo\Background\IndexNow;

/** Checks the pages which a changed setting can affect. */
final class SettingsChanged
{
    private array $pending = [];

    public function handle(ConfigEvent|Info $event): void
    {
        if ($event instanceof Info) {
            // Craft gives its config a new version whenever it saves it. From then on a worker sees the change.
            if ($event->wasChanged('configVersion')) {
                $this->flush();
            }
            return;
        }
        if (preg_match('/^livehandSeo\.sitemaps\.([^.]+)$/D', $event->path, $match)) {
            FailSafe::run(static fn () => app(IndexNow::class)->customChanged($match[1], $event->oldValue, $event->newValue));
        }
        // Craft fires this before updating its working config. Keep the original
        // values for group moves and section sites which no longer exist.
        if (preg_match('/^(?:livehandSeo\.(?:defaults|identity|fullText|robotsHeaders)|plugins\.livehand-seo(?:\.settings)?|sites|siteGroups|entryTypes|sections|fields|volumes|fs|filesystems|imageTransforms)(?:\.|$)/', $event->path)) {
            $this->pending[] = $event;
        }
    }

    private function flush(): void
    {
        $changes = $this->pending;
        $this->pending = [];
        // Craft previews migrations without saving anything.
        if ($changes && !DB::connection()->pretending()) {
            DB::afterCommit(fn () => FailSafe::run(fn () => $this->refresh($changes)));
        }
    }

    private function refresh(array $changes): void
    {
        $sites = app(Sites::class)->getAllSites(true)->keyBy('uid');
        $config = app(ProjectConfig::class);
        $all = false;
        $scopes = $purge = $groups = [];
        $hasText = Rules::storesText();
        foreach ($changes as $event) {
            [$root, $uid, $kind, $key, $level, $type] = array_pad(explode('.', $event->path), 6, null);
            $old = (array)$event->oldValue;
            $new = (array)$event->newValue;
            if (preg_match('/^livehandSeo\.robotsHeaders(?:\.|$)/', $event->path) || ($hasText && self::changesText($event))) {
                // The headers aren't stored with any page. And text stored under other rules
                // is withheld until its page is checked.
                $all = true;
                $purge = $sites->pluck('id')->all();
            }
            if ($root === 'sections' && $uid) {
                // Pages in other sections can refer to the deleted entries.
                $all = $all || (!$kind && $event instanceof \CraftCms\Cms\ProjectConfig\Events\ItemRemoved);
                $scopes[] = [null, null, $uid];
                $before = $old['siteSettings'] ?? [];
                $after = $new['siteSettings'] ?? [];
                if ($before != $after || $kind === 'siteSettings') {
                    foreach (array_keys($before + $after + (array)$config->get("sections.$uid.siteSettings")) as $site) {
                        if (isset($sites[$site])) {
                            $purge[] = $sites[$site]->id;
                        }
                    }
                }
            } elseif ($root === 'sites' && !$kind && $event instanceof \CraftCms\Cms\ProjectConfig\Events\ItemRemoved) {
                // A transfer can move content to any other site with config events muted.
                $all = true;
                $purge = $sites->pluck('id')->all();
            } elseif ($root === 'sites' && $uid) {
                $scopes[] = [$uid, null];
                if ($kind === 'siteGroup') {
                    array_push($groups, $event->oldValue, $event->newValue);
                } elseif (in_array($kind, ['language', 'enabled'], true) || !$old || !$new || array_intersect_key($old, array_flip(['language','siteGroup','primary','enabled']))
                    != array_intersect_key($new, array_flip(['language','siteGroup','primary','enabled']))) {
                    array_push($groups, $old['siteGroup'] ?? null, $new['siteGroup'] ?? null, $sites->get($uid)?->getGroup()->uid);
                }
            } elseif ($root === 'siteGroups' && $uid) {
                $groups[] = $uid;
            } elseif ($root === 'livehandSeo' && $uid === 'defaults' && $key
                && in_array($kind, ['sites', 'siteOverrides', 'entryTypes'], true)) {
                $scopes[] = $kind === 'entryTypes' ? [null, $key] : [$key, $level === 'entryTypes' ? $type : null];
            } elseif ($root === 'plugins') {
                if ($kind === null) {
                    $old = $old['settings'] ?? [];
                    $new = $new['settings'] ?? [];
                } elseif ($key) {
                    $old = [$key => $event->oldValue];
                    $new = [$key => $event->newValue];
                }
                $old = ProjectConfigHelper::unpackAssociativeArrays($old);
                $new = ProjectConfigHelper::unpackAssociativeArrays($new);
                foreach (array_keys($old + $new) as $name) {
                    if (($old[$name] ?? null) === ($new[$name] ?? null)) {
                        continue;
                    }
                    if ($name === 'xDefaultSites') {
                        foreach (array_keys(($old[$name] ?? []) + ($new[$name] ?? [])) as $group) {
                            if (($old[$name][$group] ?? null) !== ($new[$name][$group] ?? null)) {
                                $groups[] = $group;
                            }
                        }
                    } elseif (in_array($name, ['autoInjectHead', 'titleSeparator', 'structuredDataEnabled',
                        'foundVideos', 'largeImagePreviews', 'llmsFullTxt', 'markdownPages', 'markdownAcceptHeader',
                        'noindexNonProduction', 'productionEnvironments'], true)) {
                        $all = true;
                        if (in_array($name, ['autoInjectHead','noindexNonProduction','productionEnvironments','markdownPages','markdownAcceptHeader'], true)) {
                            $purge = $sites->pluck('id')->all();
                        }
                    }
                }
            } else {
                // A field, entry type, volume or transform can be part of any page.
                $all = true;
            }
        }
        foreach ($sites as $site) {
            if (in_array($site->getGroup()->uid, $groups, true)) {
                $scopes[] = [$site->uid, null];
                $purge[] = $site->id;
            }
        }
        if ($all || $scopes) {
            CheckPages::start($all ? [] : array_values(array_unique($scopes, SORT_REGULAR)), array_values(array_unique($purge)));
        }
    }

    /** Whether Rules::text() changes. */
    private static function changesText(ConfigEvent $event): bool
    {
        if (preg_match('/^livehandSeo\.fullText(?:\.|$)/', $event->path)) {
            return true;
        }
        if (!str_starts_with($event->path, Defaults::CONFIG_KEY)) {
            return false;
        }
        $rules = static fn (mixed $value) => array_filter(Arr::dot([$event->path => $value]),
            static fn ($path) => in_array(substr((string)strrchr($path, '.'), 1), Defaults::TEXT_RULES, true), ARRAY_FILTER_USE_KEY);
        return $rules($event->oldValue) != $rules($event->newValue);
    }

    /** A default image or a logo can be on thousands of pages, so pages don't record those. */
    public static function forImages(array $uids): void
    {
        $config = app(ProjectConfig::class);
        $all = (array)$config->get(Defaults::CONFIG_KEY);
        $scopes = [];
        foreach ((array)$config->get('livehandSeo.identity') as $group => $identity) {
            if (in_array((string)($identity['logo'] ?? ''), $uids, true)) {
                foreach (app(Sites::class)->getAllSites(true) as $site) {
                    if ($site->getGroup()->uid === $group) {
                        $scopes[] = [$site->uid, null];
                    }
                }
            }
        }
        $collect = static function ($settings, ?string $site, ?string $type) use ($uids, &$scopes) {
            foreach ((array)($settings['ogImage'] ?? []) as $ref) {
                if (in_array(str_replace(Defaults::IMAGE_REF_ASSET, '', (string)$ref), $uids, true)) {
                    $scopes[] = [$site, $type];
                    break;
                }
            }
        };
        foreach ($all['sites'] ?? [] as $site => $settings) {
            $collect($settings, $site, null);
        }
        foreach ($all['entryTypes'] ?? [] as $type => $settings) {
            $collect($settings, null, $type);
        }
        foreach ($all[Defaults::SITE_OVERRIDES] ?? [] as $site => $overrides) {
            foreach ($overrides['entryTypes'] ?? [] as $type => $settings) {
                $collect($settings, $site, $type);
            }
        }
        if ($scopes) {
            CheckPages::start($scopes);
        }
    }
}
