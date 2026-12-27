<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use Closure;
use CraftCms\Cms\Twig\Contracts\SafeHtml;
use JsonSerializable;

/** Takes the place of the tags until the page around them is finished. */
final readonly class HeadPlaceholder implements SafeHtml, JsonSerializable
{
    /** Craft's own look like this, so whatever a site does with its HTML leaves them alone. */
    public const HTML = '<![CDATA[LIVEHAND-SEO-HEAD]]>';

    /** @param Closure(): string $tags */
    public function __construct(private Closure $tags) {}

    public function __toString(): string
    {
        return self::HTML;
    }

    /** In JSON the tags are part of a string, where they can't be put in afterwards. */
    public function jsonSerialize(): string
    {
        return ($this->tags)();
    }
}
