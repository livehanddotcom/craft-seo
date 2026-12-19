<?php

namespace livehand\seo\helpers;

use Craft;
use Throwable;
use yii\base\ExitException;

/**
 * Runs the plugin's work on a front-end request so that a failure in it
 * never fails the page: the error is logged and the page is served
 * without what the plugin would have added. A site must keep working
 * whatever goes wrong in the plugin, a broken field, a database hiccup, an
 * integration that throws.
 */
final class FailSafe
{
    /**
     * @template T
     * @template F
     * @param string $what what was being done, for the log
     * @param callable(): T $work
     * @param F $fallback returned when $work fails
     * @return T|F
     */
    public static function run(string $what, callable $work, mixed $fallback = null): mixed
    {
        try {
            return $work();
        } catch (ExitException $e) {
            // Craft::$app->end(): the response was sent on purpose.
            throw $e;
        } catch (Throwable $e) {
            Craft::error(sprintf('LiveHand SEO: %s failed, so the page was served without it: %s', $what, (string)$e), 'livehand-seo');

            return $fallback;
        }
    }
}
