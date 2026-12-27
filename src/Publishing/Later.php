<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Mcp\StdioTransport;
use Illuminate\Support\Facades\Context;

use function Illuminate\Support\defer;

/** Work nobody should wait for: after the response, or at the end of a command or job. */
final class Later
{
    /** @var array<string,\Closure> */
    private array $work = [];

    /** @param string $name Only the last one of a name runs */
    public static function run(string $name, \Closure $work): void
    {
        if (self::isStdio()) {
            // One command answers all messages, and starts each with nothing deferred.
            FailSafe::run($work);
            return;
        }
        // Laravel would keep every one of them until the end, and an import can have one for each element.
        $later = app(self::class);
        $isWaiting = isset($later->work[$name]);
        $later->work[$name] = $work;
        if (!$isWaiting) {
            defer(static function () use ($later, $name) {
                $work = $later->work[$name];
                unset($later->work[$name]);
                FailSafe::run($work);
            }, $name)->always();
        }
    }

    /** Queue a job. Without a worker it would run right here, so then it waits too. */
    public static function dispatch(string $name, object $job): void
    {
        if (config('queue.connections.'.config('queue.default').'.driver') === 'sync') {
            self::run($name, static function () use ($job) {
                dispatch($job);
            });
        } else {
            dispatch($job);
        }
    }

    public static function isStdio(): bool
    {
        return (bool)Context::getHidden(StdioTransport::ContextStdio);
    }

    /** Whether someone is waiting for a response, so there's a moment after it to work in. */
    public static function isWeb(): bool
    {
        return !app()->runningInConsole() || self::isStdio();
    }
}
