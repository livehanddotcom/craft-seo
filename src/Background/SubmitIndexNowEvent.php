<?php

declare(strict_types=1);

namespace LiveHand\Seo\Background;

use CraftCms\Cms\Site\Data\Site;

final class SubmitIndexNowEvent
{
    /** Set a status to answer this submission without sending a request. */
    public ?int $statusCode = null;

    public function __construct(public readonly Site $site, public readonly array $request)
    {
    }
}
