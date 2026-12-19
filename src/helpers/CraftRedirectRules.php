<?php

namespace livehand\seo\helpers;

use Craft;
use craft\models\Site;
use craft\web\RedirectRule;
use craft\web\UrlRule;
use ReflectionProperty;
use Throwable;

/**
 * Craft's own redirects: the rules in config/redirects.php (Craft 5.6+),
 * which Craft applies when a page would 404, just after this plugin's
 * exception listener runs. They're the developer's, set in code, so they
 * win: our redirects stand aside for a request one of them answers, and
 * the Redirects screen lists them read-only and flags ours they hide.
 *
 * Rules are built exactly as Craft's ErrorHandler builds them.
 */
final class CraftRedirectRules
{
    /** @var list<RedirectRule>|null */
    private static ?array $rules = null;

    /**
     * The rules, in the file's order.
     *
     * @return list<RedirectRule>
     */
    public static function all(): array
    {
        if (self::$rules !== null) {
            return self::$rules;
        }
        if (!class_exists(RedirectRule::class)) {
            return self::$rules = [];
        }
        try {
            $config = Craft::$app->getConfig()->getConfigFromFile('redirects');
            $rules = [];
            foreach (is_array($config) ? $config : [] as $from => $rule) {
                if (!$rule instanceof RedirectRule) {
                    $config = is_string($rule) ? ['to' => $rule] : (array)$rule;
                    /** @var RedirectRule $rule */
                    $rule = Craft::createObject(['class' => RedirectRule::class, 'from' => (string)$from, ...$config]);
                }
                $rules[] = $rule;
            }
        } catch (Throwable $e) {
            Craft::warning('Couldn’t read config/redirects.php: ' . $e->getMessage(), __METHOD__);
            $rules = [];
        }

        return self::$rules = $rules;
    }

    /** Whether one of Craft's rules will redirect the current request. */
    public static function answersRequest(): bool
    {
        foreach (self::all() as $rule) {
            try {
                if ($rule->getMatch() !== null) {
                    return true;
                }
            } catch (Throwable) {
                // Craft would hit the same error; leave the request to it.
                return true;
            }
        }

        return false;
    }

    /**
     * The first rule that answers a site path (as our redirects store them:
     * no leading slash, relative to the site), or null. Rules with their own
     * match function can't be tested without a request, so they're skipped.
     */
    public static function matchPath(string $path, ?Site $site): ?RedirectRule
    {
        // Craft matches the request's full path: the site's base path, then the page's.
        $base = $site !== null ? trim((string)parse_url((string)$site->getBaseUrl(), PHP_URL_PATH), '/') : '';
        $subject = ltrim(($base !== '' ? $base . '/' : '') . ltrim($path, '/'), '/');
        foreach (self::all() as $rule) {
            if (self::hasCustomMatch($rule)) {
                continue;
            }
            if (str_contains($rule->from, '<')) {
                if (@preg_match(self::pattern($rule), $subject) === 1) {
                    return $rule;
                }
            } elseif (($rule->caseSensitive ? strcmp($rule->from, $subject) : strcasecmp($rule->from, $subject)) === 0) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * The rules for the Redirects screen.
     *
     * @return list<array{from: string, to: string|null, statusCode: int, custom: bool}>
     */
    public static function forDisplay(): array
    {
        return array_map(static fn(RedirectRule $rule): array => [
            'from' => '/' . ltrim($rule->from, '/'),
            'to' => self::hasCustomMatch($rule) ? null : $rule->to,
            'statusCode' => $rule->statusCode,
            'custom' => self::hasCustomMatch($rule),
        ], self::all());
    }

    /** Forgets the rules read this request (tests change the file). */
    public static function reset(): void
    {
        self::$rules = null;
    }

    public static function hasCustomMatch(RedirectRule $rule): bool
    {
        // The closure is private; reading it is the only way to tell.
        return (new ReflectionProperty(RedirectRule::class, '_match'))->isInitialized($rule);
    }

    /** Craft's own conversion of a `<name:pattern>` rule to a regex (RedirectRule::toRegexPattern()). */
    private static function pattern(RedirectRule $rule): string
    {
        $tokens = [];
        $tokenized = (string)preg_replace_callback('/<([\w._-]+):?([^>]+)?>/', static function(array $match) use (&$tokens): string {
            $token = '<' . $match[1] . '>';
            $tokens[$token] = '(?P<' . $match[1] . '>' . strtr($match[2] ?? '[^\/]+', UrlRule::regexTokens()) . ')';

            return $token;
        }, $rule->from);
        $pattern = strtr($tokenized, array_merge($tokens, [
            '.' => '\\.', '*' => '\\*', '$' => '\\$', '[' => '\\[', ']' => '\\]', '(' => '\\(', ')' => '\\)',
        ]));

        return '`^' . $pattern . '$`' . ($rule->caseSensitive ? 'u' : 'iu');
    }
}
