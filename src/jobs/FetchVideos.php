<?php

namespace livehand\seo\jobs;

use craft\queue\BaseJob;
use livehand\seo\engine\Video\VideoLink;
use livehand\seo\helpers\Jobs;
use livehand\seo\Plugin;
use yii\queue\RetryableJobInterface;

/**
 * Asks YouTube, Vimeo, Wistia or Loom about videos a page shows, then refreshes the pages
 * showing them (see services\Videos). Its own job, so a slow or unreachable
 * provider never holds up saving or viewing a page.
 */
class FetchVideos extends BaseJob implements RetryableJobInterface
{
    /** @var list<array{0: string, 1: string, 2: string|null}> provider, ID and Vimeo hash of each */
    public array $videos = [];

    public function execute($queue): void
    {
        $links = [];
        foreach ($this->videos as $video) {
            if (is_array($video) && in_array($video[0] ?? null, VideoLink::PROVIDERS, true) && is_string($video[1] ?? null)) {
                $links[] = new VideoLink($video[0], $video[1], is_string($video[2] ?? null) ? $video[2] : null);
            }
        }
        Plugin::getInstance()->getVideos()->fetch($links);
    }

    public function getTtr(): int
    {
        return 60 + 15 * count($this->videos);
    }

    /** A failure is stored and asked again a day later; no retry loop. */
    public function canRetry($attempt, $error): bool
    {
        return false;
    }

    protected function defaultDescription(): ?string
    {
        return Jobs::describe('Getting details of {count, plural, =1{1 video} other{# videos}} from video sites', ['count' => count($this->videos)]);
    }
}
