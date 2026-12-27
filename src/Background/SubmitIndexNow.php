<?php

declare(strict_types=1);

namespace LiveHand\Seo\Background;

use LiveHand\Seo\Cp\Text;
use LiveHand\Seo\Publishing\Publisher;

/** Tells search engines about the changed addresses which are waiting in the database. */
final class SubmitIndexNow extends SlicedJob
{
    protected static function isWaiting(): bool
    {
        return IndexNow::isWaiting();
    }

    protected function work(Publisher $publisher): void
    {
        $this->setProgress(1, Text::prep('Sending changed URLs'));
        app(IndexNow::class)->submit();
    }

    protected function defaultDescription(): string
    {
        return Text::prep('Telling search engines about changed pages');
    }
}
