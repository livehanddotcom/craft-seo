<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Queue\Job;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use LiveHand\Seo\Background\PublishChanges;
use LiveHand\Seo\Cp\Text;
use LiveHand\Seo\Engine\Video\VideoLink;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Plugin;

final class FetchVideo extends Job
{
    private const KEPT = ['title' => 500, 'description' => 5000, 'thumbnail_url' => 2000,
        'upload_date' => 32, 'duration' => 12, 'author_name' => 200];

    public function __construct(public readonly VideoLink $link)
    {
        parent::__construct();
    }

    private static function stale(?object $row): bool
    {
        return !$row || !$row->fetchedAt || $row->fetchedAt < now()->utc()->subDays($row->failed ? 1 : 30)->toDateTimeString();
    }

    /** Look the video up again, after this request, if what we know about it is old. */
    public static function refresh(VideoLink $link, ?object $row): void
    {
        if (self::stale($row)) {
            DB::afterCommit(static fn () => FailSafe::run(static fn () => Later::dispatch('livehand-seo:video:'.$link->key(), new self($link))));
        }
    }

    protected function defaultDescription(): string
    {
        return Text::prep('Updating SEO video metadata');
    }

    public function handle(): void
    {
        if (!Plugin::isEnabled() || !Plugin::settings()->foundVideos || !Feature::FoundVideos->enabled()) {
            return;
        }
        $this->setProgress(1, Text::prep('Checking video details'));
        $key = $this->link->key();
        $table = DB::table('livehandseo_videos');
        $row = (clone $table)->where('videoKey', $key)->first();
        if (!self::stale($row)) {
            return;
        }

        // Only the engine's known provider URLs are queried, off the request.
        $answer = FailSafe::run(function () {
            $response = Http::acceptJson()->timeout(10)->connectTimeout(5)->withoutRedirecting()->get($this->link->oembedUrl());
            if (!$response->ok()) {
                return $response->clientError() && $response->status() !== 429 ? false : null;
            }
            return $response->json();
        });
        $before = json_decode($row->details ?? 'null', true);
        $details = is_array($answer) ? self::kept($answer) : null;
        $usable = $details && $this->link->video($details);
        $after = $usable ? $details : ($answer === null ? $before : null);
        $now = now()->utc();
        // Together, because the next try leaves details which are up to date alone.
        DB::transaction(static function () use ($table, $key, $before, $after, $usable, $now) {
            $table->upsert([[
                'videoKey' => $key, 'details' => $after ? json_encode($after, JSON_THROW_ON_ERROR) : null,
                'fetchedAt' => $now, 'failed' => !$usable, 'dateCreated' => $now,
                'dateUpdated' => $now, 'uid' => (string)Str::uuid(),
            ]], ['videoKey'], ['details', 'fetchedAt', 'failed', 'dateUpdated']);
            if ($after != $before) {
                Changes::pages(DB::table('livehandseo_dependencies')->where('dependency', 'video:'.$key)->distinct()->pluck('elementId')
                    ->map(intval(...))->all());
            }
        });
        PublishChanges::startIfDue();
    }

    private static function kept(array $answer): array
    {
        $kept = [];
        foreach (self::KEPT as $field => $max) {
            $value = $answer[$field] ?? null;
            if (is_int($value)) {
                $kept[$field] = $value;
            } elseif (is_float($value) && is_finite($value)) {
                // Wistia's length has decimals.
                $kept[$field] = (int)round($value);
            } elseif (is_string($value) && trim($value) !== '') {
                $kept[$field] = mb_substr(trim($value), 0, $max);
            }
        }

        return $kept;
    }
}
