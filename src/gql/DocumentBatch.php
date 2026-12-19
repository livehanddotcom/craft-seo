<?php

namespace livehand\seo\gql;

use craft\base\ElementInterface;
use livehand\seo\engine\Document\SeoDocument;

/** Elements whose documents one query loads together; see DocumentLoader. */
final class DocumentBatch
{
    /** @var array<string, ElementInterface> keyed "elementId:siteId" */
    public array $elements = [];

    /** @var array<string, SeoDocument>|null keyed "elementId:siteId"; null until loaded */
    public ?array $documents = null;
}
