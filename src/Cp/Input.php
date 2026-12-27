<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Request values a controller expects as text. A form can post a list
 * where text is expected (`source[]=x`); casting that to a string fails
 * with a server error, so it's refused as a bad request instead.
 */
final class Input
{
    /** @throws BadRequestHttpException when the value is a list or an object */
    public static function text(mixed $value): string
    {
        if ($value === null || is_scalar($value)) {
            return (string)$value;
        }

        throw new BadRequestHttpException('Expected text, not a list.');
    }
}
