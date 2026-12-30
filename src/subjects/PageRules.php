<?php

namespace livehand\seo\subjects;

use livehand\seo\engine\Document\Image;
use livehand\seo\engine\Schema\Identity;
use livehand\seo\engine\Site\SiteContext;

/**
 * What all pages of a site with no element behind them share (see
 * PageSubject). Plain data, so it can be cached: a page whose heading
 * follows the visitor ("Results for …") gets new tags on every view, and
 * shouldn't have to look all this up again.
 */
final readonly class PageRules
{
    /**
     * @param array<string, mixed> $defaults the site's SEO defaults
     * @param Image|null $image the default image in those
     */
    public function __construct(
        public SiteContext $context,
        public array $defaults,
        public ?Identity $identity,
        public ?Image $image,
    ) {
    }
}
