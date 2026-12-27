<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Route\RedirectRule;
use CraftCms\Cms\Site\Data\Site;
use Illuminate\Http\Request;
use Illuminate\Support\Uri;

/** What Craft answers with its own routes and the rules in config/craft/redirects.php. */
final class CraftRedirectRules
{
    public static function all(): array
    {
        $rules = [];
        foreach (config('craft.redirects', []) as $from => $rule) {
            $rules[] = RedirectRule::fromConfig($from, $rule);
        }

        return $rules;
    }

    public static function forDisplay(): array
    {
        return array_map(static fn (RedirectRule $rule): array => [
            'from' => $rule->from,
            'to' => $rule->to,
            'statusCode' => $rule->statusCode,
            'custom' => $rule->match !== null,
        ], self::all());
    }

    public static function matchPath(string $path, Site $site): ?RedirectRule
    {
        $request = null;
        foreach (self::all() as $rule) {
            if ($rule->getMatch($request ??= self::request($site, $path)) !== null) {
                return $rule;
            }
        }

        return null;
    }

    /** A request for a path of a site as Craft compares it: without the folder the site is in, which its URL still has. */
    public static function request(Site $site, string $path): Request
    {
        $base = rtrim((string)$site->getBaseUrl(), '/');
        $folder = trim(rawurldecode((string)parse_url($base, PHP_URL_PATH)), '/');
        $path = implode('/', array_map(rawurlencode(...), explode('/', $path)));

        // A host with special characters has to be written as browsers send it.
        return Request::create((string)Uri::of("$base/$path"), server: $folder === '' ? []
            : ['SCRIPT_NAME' => "/$folder/index.php", 'SCRIPT_FILENAME' => 'index.php']);
    }
}
