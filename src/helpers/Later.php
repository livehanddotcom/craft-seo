<?php

namespace livehand\seo\helpers;

use craft\web\Response;
use yii\base\Event;

/**
 * Work that nobody has to wait for: it runs once the response is with the
 * visitor.
 */
final class Later
{
    /** @var list<array{string, callable(): mixed}>|null null until something waits */
    private static ?array $waiting = null;

    /**
     * Runs $work once the response is sent. If it fails, that's logged.
     * Craft's own "after request" has been by then: what waits for that
     * would never happen.
     *
     * @param string $what what is being done, for the log
     * @param callable(): mixed $work
     */
    public static function run(string $what, callable $work): void
    {
        if (self::$waiting === null) {
            self::$waiting = [];
            Event::on(Response::class, Response::EVENT_AFTER_SEND, static function(): void {
                [$waiting, self::$waiting] = [self::$waiting ?? [], []];
                if ($waiting !== []) {
                    self::finishResponse();
                }
                foreach ($waiting as [$what, $work]) {
                    FailSafe::run($what, $work);
                }
            });
        }
        self::$waiting[] = [$what, $work];
    }

    /**
     * Hands the response to the visitor now, under PHP-FPM: whoever asked
     * for the page doesn't wait for what the plugin does after it.
     */
    public static function finishResponse(): void
    {
        if (function_exists('fastcgi_finish_request') && PHP_SAPI === 'fpm-fcgi') {
            fastcgi_finish_request();
        }
    }
}
