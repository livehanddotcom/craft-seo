<?php

declare(strict_types=1);

namespace LiveHand\Seo\Import;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Queue\Job;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use LiveHand\Seo\Background\RenewsReservation;
use LiveHand\Seo\Cp\Text;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Plugin;

final class ImportValues extends Job
{
    use RenewsReservation;

    public int $tries = 0;
    public int $maxExceptions = 3;
    public int $timeout = 1800;
    private string $checkpoint;

    public function __construct(public string $source, public int $userId)
    {
        parent::__construct();
        $this->checkpoint = 'livehand-seo:import:'.Str::uuid();
    }

    protected function defaultDescription(): string
    {
        return Text::prep('Importing SEO field values');
    }

    private function allowed(): bool
    {
        return Feature::Importers->enabled() && app(GeneralConfig::class)->allowAdminChanges
            && User::find()->id($this->userId)->status(User::STATUS_ACTIVE)->one()?->isAdmin();
    }

    public function handle(): void
    {
        if (!Plugin::isEnabled()) {
            $this->fail('The SEO plugin is turned off. Turn it on, then retry this job.');
            return;
        }
        if (!$this->allowed()) {
            logger()->warning("Cancelled SEO import for inactive or unauthorized user {$this->userId}.");
            return;
        }
        // One token per delivery, even when the queue reuses the payload.
        $owner = (string)Str::uuid();
        $alive = $this->checkpoint.':alive';
        $guard = fn () => Cache::lock($this->checkpoint.':guard', 10);
        if (!$guard()->block(5, fn () => Cache::add($alive, $owner, 150))) {
            return;
        }
        $pulse = function () use ($guard, $alive, $owner): void {
            if (!$this->renewReservation()) {
                return;
            }
            $guard()->block(5, static function () use ($alive, $owner): void {
                if (Cache::get($alive) !== $owner) {
                    throw new \RuntimeException('Import reservation expired.');
                }
                Cache::put($alive, $owner, 150);
            });
        };
        try {
            $pulse();
            $this->runImport($pulse);
        } finally {
            $guard()->block(5, static function () use ($alive, $owner): void {
                if (Cache::get($alive) === $owner) {
                    Cache::forget($alive);
                }
            });
        }
    }

    private function runImport(\Closure $pulse): void
    {
        $class = match ($this->source) {
            'ether' => EtherImport::class,
            'seomatic' => SeomaticImport::class,
            default => throw new \InvalidArgumentException('Unknown SEO source.'),
        };
        $import = new $class((int)Cache::get($this->checkpoint, 0), function (int $cursor) use ($pulse): void {
            $pulse();
            Cache::put($this->checkpoint, $cursor, now()->addWeek());
            if (!$this->allowed()) {
                throw new \RuntimeException('SEO import permission changed.');
            }
        }, $pulse);
        $result = $import->importFieldValues();
        foreach ($result['notes'] as $item) {
            logger()->warning($item['note']->message, ['count' => $item['count']]);
        }
        $pulse();
        Cache::forget($this->checkpoint);
    }
}
