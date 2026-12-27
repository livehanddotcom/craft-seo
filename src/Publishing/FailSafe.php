<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Update\Updates;
use Illuminate\Database\QueryException;
use Throwable;

final class FailSafe
{
    public static function run(callable $operation, mixed $fallback = null): mixed
    {
        try {
            return $operation();
        } catch (Throwable $exception) {
            self::report($exception);

            return $fallback;
        }
    }

    public static function report(Throwable $exception): void
    {
        try {
            // While Craft updates a site, our tables can still be those of the last version.
            // The check after an update goes over every page.
            if (!$exception instanceof QueryException || !self::quiet(app(Updates::class)->isUpdatePending(...))) {
                report($exception);
            }
        } catch (Throwable) {
            // Logging can fail alongside the database.
        }
    }

    /** For something which can fail normally. */
    public static function quiet(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (Throwable) {
            return null;
        }
    }
}
