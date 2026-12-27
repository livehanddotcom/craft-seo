<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

/** Another process has published this entry since it was read. */
final class Conflict extends \RuntimeException
{
    public function __construct(public readonly int $elementId)
    {
        parent::__construct("Page $elementId was published by another process.");
    }
}
