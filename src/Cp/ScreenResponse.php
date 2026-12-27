<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Http\Responses\CpScreenResponse;
use Stringable;

/**
 * A control panel screen of this plugin. Its HTML is in an element with a class of ours,
 * because our styles load on every control panel page and may only change our screens.
 */
final class ScreenResponse extends CpScreenResponse
{
    public function contentHtml(callable|string|Stringable|null $value): CpScreenResponse
    {
        return parent::contentHtml(self::ours($value));
    }

    public function pageSidebarHtml(callable|string|Stringable|null $value): CpScreenResponse
    {
        return parent::pageSidebarHtml(self::ours($value));
    }

    private static function ours(callable|string|Stringable|null $html): ?\Closure
    {
        return $html === null ? null : static fn(): string => '<div class="lh-seo-screen">'
            .(!is_string($html) && is_callable($html) ? $html() : $html).'</div>';
    }
}
