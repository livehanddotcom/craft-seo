<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Queue\Job;
use LiveHand\Seo\Plugin;

final class VerifyBots extends Job
{
    public int $tries = 1;
    public int $timeout = 600;

    protected function defaultDescription(): string
    {
        return Text::prep('Checking search engine crawlers');
    }

    public function handle(BotVerification $checks): void
    {
        if (!Plugin::isEnabled()) {
            return;
        }
        if (!$checks->isEnabled()) {
            $checks->abandonPending();
        } elseif ($checks->run()) {
            $checks->queueJob(60);
        }
    }
}
