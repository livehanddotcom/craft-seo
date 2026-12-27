<?php

declare(strict_types=1);

namespace LiveHand\Seo\Background;

use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Queue\Jobs\BeanstalkdJob;
use Illuminate\Support\Facades\DB;

trait RenewsReservation
{
    private int $lastBeat = 0;

    /** Keep this reservation alive without changing retry times for other jobs. */
    private function renewReservation(): bool
    {
        $now = time();
        if ($now === $this->lastBeat) {
            return false;
        }
        $this->lastBeat = $now;
        $job = $this->job;
        if ($job instanceof DatabaseJob) {
            $config = config('queue.connections.'.$job->getConnectionName());
            DB::connection($config['connection'] ?? null)->table($config['table'])
                ->where('id', $job->getJobId())->where('attempts', $job->attempts())
                ->update(['reserved_at' => $now]);
        } elseif ($job instanceof BeanstalkdJob) {
            $this->touch($job->getPheanstalk(), $job->getPheanstalkJob());
        }
        return true;
    }

    // Pheanstalk is an optional Laravel dependency.
    private function touch(object $client, object $job): void
    {
        $client->touch($job);
    }
}
