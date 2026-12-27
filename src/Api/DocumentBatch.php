<?php

declare(strict_types=1);

namespace LiveHand\Seo\Api;

use CraftCms\Cms\Entry\Elements\Entry;
use LiveHand\Seo\Engine\Document\SeoDocument;

/** Elements whose documents one query loads together; see DocumentLoader. */
final class DocumentBatch
{
    /** @var array<string, Entry> keyed "elementId:siteId" */
    public array $elements = [];

    /** @var array<string, SeoDocument>|null keyed "elementId:siteId"; null until loaded */
    public ?array $documents = null;
}
