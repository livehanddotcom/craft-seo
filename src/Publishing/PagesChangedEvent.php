<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

/** Stored tags or structured data changed. Static copies of these pages are stale. */
final readonly class PagesChangedEvent
{
    /**
     * @param array<class-string, list<int>> $elementIds
     * @param list<int> $siteIds
     * @param list<string> $urls The addresses of changed pages without an entry
     */
    public function __construct(public array $elementIds, public array $siteIds, public array $urls = []) {}
}
