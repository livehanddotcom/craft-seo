<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * This request or job can't publish anything: Craft's settings changed since it started, or
 * it previews a draft. The next one can.
 */
final class RefreshUnavailable extends \RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('This request can’t refresh SEO tags. The next one can.');
    }
}
