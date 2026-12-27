<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Shared\Models\Info;
use Illuminate\Support\Facades\DB;

/**
 * Craft loads the current settings before each request, job and MCP message.
 * Another process can still change them before this one stores a page.
 */
final class BuildVersion
{
    /** The settings this operation is using, including its own changes. */
    public static function loaded(): string
    {
        return (string)Info::fetch()->getAttribute('configVersion');
    }

    public static function current(): string
    {
        return (string)DB::table('info')->useWritePdo()->where('id', 1)->value('configVersion');
    }

    /** Don't store a page rendered with settings that have since been replaced. */
    public static function ensureCurrent(): string
    {
        $version = self::current();
        if ($version !== self::loaded()) {
            throw new RefreshUnavailable();
        }
        return $version;
    }
}
