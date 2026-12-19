<?php

namespace livehand\seo\jobs;

use craft\queue\BaseJob;
use livehand\seo\helpers\Jobs;
use livehand\seo\Plugin;
use yii\queue\RetryableJobInterface;

/**
 * Copies every page's SEO by Ether field values into its LiveHand SEO
 * field, after LiveHand → Import from SEO by Ether has saved the defaults.
 * Only blank values are filled, so running it again is safe.
 */
class ImportEtherValues extends BaseJob implements RetryableJobInterface
{
    public function execute($queue): void
    {
        Plugin::getInstance()->getEtherImport()->importFieldValues(
            function(int $done, int $total) use ($queue): void {
                $this->setProgress($queue, $total > 0 ? $done / $total : 1);
            },
        );
    }

    /** Large sites have many thousands of pages to save. */
    public function getTtr(): int
    {
        return 3600;
    }

    /** Safe to repeat: it only fills blanks. */
    public function canRetry($attempt, $error): bool
    {
        return $attempt < 2;
    }

    protected function defaultDescription(): ?string
    {
        return Jobs::describe('Importing SEO by Ether field values');
    }
}
