<?php

declare(strict_types=1);

namespace LiveHand\Seo\Field;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use LiveHand\Seo\Plugin;

use function CraftCms\Cms\template;

/** What the SEO field shows between its inputs. */
final class FieldHtml
{
    /** Tells the boxes in the sidebar which field on the screen is about the same page. */
    public static function page(Entry $entry): string
    {
        return "{$entry->id}-{$entry->siteId}";
    }

    /**
     * By where it goes: "top", "previews" and "schema" have a place of their own, the
     * others go below the input they're named after.
     *
     * @param array<string, mixed> $preview {@see \LiveHand\Seo\Publishing\Documents::preview()}
     * @return array<string, string>
     */
    public static function parts(Entry $entry, string $handle, array $preview): array
    {
        $canEditDefaults = Gate::allows(Plugin::PERMISSION_DEFAULTS) && Route::has('livehand-seo.defaults');
        $render = static fn (string $name, array $variables): string => template("livehand-seo/_field/{$name}", $variables, TemplateMode::Cp);
        $parts = [
            'top' => $render('_top', [
                'findings' => $preview['findings'],
                'allowAdminChanges' => app(GeneralConfig::class)->allowAdminChanges,
                'defaultsUrl' => $canEditDefaults ? 'livehand/seo/defaults/entry-types/'.$entry->getType()->id : null,
            ]),
            'previews' => $render('_previews', ['preview' => $preview, 'handle' => $handle, 'page' => self::page($entry)]),
            'schema' => $preview['schema'] ? $render('_schema', ['schema' => $preview['schema']]) : '',
        ];
        foreach ($preview['trace'] as $key => $entries) {
            $parts[$key] = $render('_below', [
                'key' => $key,
                'entries' => $entries,
                'canEditDefaults' => $canEditDefaults,
                'hasMeter' => in_array($key, ['title', 'description'], true),
            ]);
        }

        return $parts;
    }
}
