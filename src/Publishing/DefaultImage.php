<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use LiveHand\Seo\Engine\Resolve\DocumentField;
use LiveHand\Seo\Engine\Resolve\Layer;
use LiveHand\Seo\Engine\Resolve\ResolveContext;
use LiveHand\Seo\Engine\Resolve\ValueSet;

/**
 * The entry type's and the site's default images, tried in that order. This runs
 * after the page's own values, so a page with its own image looks none of them up.
 */
final readonly class DefaultImage implements Layer
{
    /** @param list<string> $images */
    public function __construct(private array $images) {}

    public function name(): string
    {
        return 'Default image';
    }

    public function values(ResolveContext $context, ValueSet $resolved): ValueSet
    {
        if ($resolved->get(DocumentField::OgImage) === null) {
            foreach ($this->images as $ref) {
                if ($image = $context->subject->image($ref)) {
                    return ValueSet::empty()->with(DocumentField::OgImage, $image, "default image ({$ref})");
                }
            }
        }
        return ValueSet::empty();
    }
}
