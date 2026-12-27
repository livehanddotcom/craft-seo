<?php

declare(strict_types=1);

namespace LiveHand\Seo\Background;

use CraftCms\Cms\Queue\Job;
use LiveHand\Seo\Cp\Text;
use LiveHand\Seo\Plugin;

final class RunDoctor extends Job
{
    use RenewsReservation;

    // Transports with a visibility timeout can deliver another copy while
    // this worker is alive. Let the handler discard it before counting errors.
    public int $tries = 0;
    public int $maxExceptions = 1;
    public int $timeout = 1800;

    public function __construct(public ?int $siteId, public string $token)
    {
        parent::__construct();
    }

    protected function defaultDescription(): string
    {
        return Text::prep('Checking the live site');
    }

    public function heartbeat(): void
    {
        if ($this->renewReservation()) {
            app(Doctor::class)->pulse($this->token);
        }
    }

    public function failed(?\Throwable $error): void
    {
        $doctor = app(Doctor::class);
        if (!$doctor->workerAlive($this->token)) {
            $doctor->finished($this->token);
        }
    }

    public function handle(Doctor $doctor): void
    {
        if (!Plugin::isEnabled()) {
            $doctor->finished($this->token);
            return;
        }
        if ($doctor->workerAlive($this->token) || !$doctor->ownsRun($this->token) || !$doctor->isRunning()) {
            return;
        }
        $doctor->run($this->siteId, progress: function (int $done, int $total, string $label) {
            $this->setProgress(min(100, max(0, (int)(100 * $done / max(1, $total)))), $label);
        }, worker: $this);
    }
}
