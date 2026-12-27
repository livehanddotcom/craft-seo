<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Element\Jobs\ApplyNewPropagationMethod;
use CraftCms\Cms\Element\Jobs\LocalizeRelations;
use CraftCms\Cms\Field\Events\FieldMergeFromCompleted;
use CraftCms\Cms\Queue\BatchedJob;
use CraftCms\Cms\Search\Jobs\FindAndReplace;
use CraftCms\Cms\Site\Events\PrimarySiteChanged;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\DB;
use LiveHand\Seo\Background\CheckPages;

/**
 * Large changes which Craft makes in the database without announcing the elements.
 * These are hints, so that the common ones show at once. CheckPages finds every other
 * change, so a missed hint costs time and never correctness. Don't watch SQL here.
 */
final class CraftChanges
{
    private const JOBS = [FindAndReplace::class, LocalizeRelations::class, ApplyNewPropagationMethod::class];
    private const COMMANDS = ['craft:elements:delete-all-of-type'];

    /** The current job, and whether it has queued its next batch. */
    private ?string $running = null;
    private bool $isContinued = false;

    public function handle(JobProcessing|JobQueued|JobProcessed|JobFailed|CommandFinished|FieldMergeFromCompleted|PrimarySiteChanged $event): void
    {
        if ($event instanceof JobQueued) {
            if ($this->running && $event->job instanceof BatchedJob && $event->job::class === $this->running && $event->job->batchIndex > 0) {
                $this->isContinued = true;
            }
            return;
        }
        if ($event instanceof JobProcessing || $event instanceof JobProcessed || $event instanceof JobFailed) {
            $class = $event->job->payload()['data']['commandName'] ?? null;
            if (!in_array($class, self::JOBS, true)) {
                return;
            }
            $isDone = !$event instanceof JobProcessing && !$this->isContinued
                && !($event instanceof JobProcessed && $event->job->isReleased());
            $this->running = $event instanceof JobProcessing ? $class : null;
            $this->isContinued = false;
            if (!$isDone) {
                return;
            }
        } elseif ($event instanceof CommandFinished && !in_array($event->command, self::COMMANDS, true)) {
            return;
        }
        DB::afterCommit(static fn () => FailSafe::run(static fn () => CheckPages::start()));
    }
}
