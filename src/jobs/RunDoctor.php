<?php

namespace livehand\seo\jobs;

use craft\queue\BaseJob;
use livehand\seo\helpers\Jobs;
use livehand\seo\Plugin;
use yii\queue\RetryableJobInterface;

/**
 * Runs the Doctor in the background, started from LiveHand → Doctor.
 */
class RunDoctor extends BaseJob implements RetryableJobInterface
{
    /** One site only; null checks every site. */
    public ?int $siteId = null;

    public function execute($queue): void
    {
        Plugin::getInstance()->getDoctor()->run(
            $this->siteId,
            progress: function(int $done, int $total, string $label) use ($queue): void {
                $this->setProgress($queue, $total > 0 ? $done / $total : 1, $label);
            },
        );
    }

    /** Each URL can take up to 25 s when a server hangs; a slow site still finishes. */
    public function getTtr(): int
    {
        return 1800;
    }

    /** A failed run is started again by hand, not retried in a loop. */
    public function canRetry($attempt, $error): bool
    {
        return false;
    }

    protected function defaultDescription(): ?string
    {
        return Jobs::describe('Checking the live site');
    }
}
