<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Site\Data\Site;

final class RegisterSitemapUrlsEvent
{
    /** @var list<array{url: string, lastmod?: string|\DateTimeInterface|null}> */
    public array $urls = [];

    public function __construct(public readonly Site $site) {}
}
