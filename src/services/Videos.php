<?php

namespace livehand\seo\services;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use DateTime;
use livehand\seo\db\Table;
use livehand\seo\engine\Subject\FoundVideo;
use livehand\seo\engine\Video\VideoLink;
use livehand\seo\Feature;
use livehand\seo\jobs\FetchVideos;
use livehand\seo\Plugin;
use Throwable;
use yii\base\Component;

/**
 * YouTube, Vimeo, Wistia and Loom videos found in pages' content (see ElementSubject::
 * videos()), described from their oEmbed answers.
 *
 * Pages read only what's stored here, so resolving or viewing a page never
 * calls a video site. A video not stored yet (or not asked about for a
 * while) is noted as wanted; after the page is stored, a FetchVideos job
 * asks for it and then refreshes every page that shows it. A private or
 * deleted video (a 4xx answer) is left out; when the provider can't be
 * reached, the last answer stands. Either way it's asked again a day later.
 */
class Videos extends Component
{
    /** Answers are asked for again after this long, in case the title or thumbnail changed. */
    public const REFRESH_AFTER = 'P30D';

    /** A failed answer is asked for again after this long. */
    public const RETRY_AFTER = 'P1D';

    /** The oEmbed fields kept, with their longest length. */
    private const KEPT = ['title' => 500, 'description' => 5000, 'thumbnail_url' => 2000, 'upload_date' => 32, 'duration' => 12, 'author_name' => 200];

    /**
     * Replaces the HTTP request for an oEmbed URL (tests): returns the
     * decoded answer, false when the video is gone (private or deleted),
     * or null when the provider couldn't answer.
     *
     * @var (callable(string): (array<string, mixed>|false|null))|null
     */
    public $fetcher = null;

    /** @var array<string, array{details: ?array<string, mixed>, fetchedAt: ?string, failed: bool}|false> stored rows by key, false for none */
    private array $rows = [];

    /** @var array<string, VideoLink> videos to ask about after the current page is stored */
    private array $wanted = [];

    /** Whether pages describe the videos in their content. */
    public function isEnabled(): bool
    {
        $plugin = Plugin::getInstance();

        return $plugin->getSettings()->foundVideos
            && $plugin->getDocuments()->structuredDataEnabled()
            && $plugin->hasFeature(Feature::FoundVideos);
    }

    /**
     * The video as stored, or null when its details aren't known (yet).
     * Missing or stale details are noted as wanted: see queueWanted().
     */
    public function video(VideoLink $link): ?FoundVideo
    {
        $row = $this->row($link->key());
        if ($row === false || self::isStale($row)) {
            $this->wanted[$link->key()] = $link;
        }
        $details = $row !== false ? $row['details'] : null;

        return is_array($details) ? $link->video($details) : null;
    }

    /** Queues one job asking about the videos noted as wanted, if any. */
    public function queueWanted(): void
    {
        if ($this->wanted === []) {
            return;
        }
        $links = array_values($this->wanted);
        $this->wanted = [];
        Craft::$app->getQueue()->push(new FetchVideos([
            'videos' => array_map(static fn(VideoLink $link): array => [$link->provider, $link->id, $link->hash], $links),
        ]));
    }

    /**
     * Asks the video site about each video still missing or stale, stores
     * the answers, and refreshes the pages showing a video whose details
     * changed.
     *
     * @param list<VideoLink> $links
     */
    public function fetch(array $links): void
    {
        $changed = [];
        foreach ($links as $link) {
            $key = $link->key();
            unset($this->rows[$key]);
            $row = $this->row($key);
            if ($row !== false && !self::isStale($row)) {
                // Another job got there first.
                continue;
            }
            $answer = $this->ask($link->oembedUrl());
            $before = $row !== false ? $row['details'] : null;
            $details = is_array($answer) ? self::kept($answer) : null;
            $usable = $details !== null && $link->video($details) !== null;
            // Unreachable: the last answer stands. Gone, or unusable: the video is left out.
            $after = $usable ? $details : ($answer === null ? $before : null);
            $this->store($key, $after, !$usable);
            if ($after != $before) {
                $changed[] = $key;
            }
        }
        if ($changed !== []) {
            Plugin::getInstance()->getDependencies()->queueDependents(array_map(Dependencies::videoKey(...), $changed));
        }
    }

    /**
     * Reads the stored details of these videos in one query (a batch of
     * pages, from their recorded dependencies), dropping what earlier
     * batches read: a long-running worker would otherwise keep old answers.
     *
     * @param list<string> $keys
     */
    public function preload(array $keys): void
    {
        $this->rows = [];
        $keys = array_values(array_unique($keys));
        foreach (array_chunk($keys, 500) as $chunk) {
            foreach ((new Query())->select(['videoKey', 'details', 'fetchedAt', 'failed'])->from(Table::VIDEOS)->where(['videoKey' => $chunk])->all() as $row) {
                $this->rows[(string)$row['videoKey']] = self::fromRow($row);
            }
            foreach ($chunk as $key) {
                $this->rows[$key] ??= false;
            }
        }
    }

    /** Forgets what was read (tests). */
    public function forget(): void
    {
        $this->rows = [];
        $this->wanted = [];
    }

    /** @return array<string, mixed>|false|null the decoded answer, false when the video is gone, null when the provider couldn't answer */
    private function ask(string $url): array|false|null
    {
        try {
            if ($this->fetcher !== null) {
                return ($this->fetcher)($url);
            }
            $response = Craft::createGuzzleClient(['timeout' => 10, 'connect_timeout' => 5])->get($url, [
                'headers' => ['Accept' => 'application/json'],
                'http_errors' => false,
            ]);
            $status = $response->getStatusCode();
            if ($status !== 200) {
                Craft::info("oEmbed answered {$status} for {$url}", __METHOD__);

                // 401, 403, 404: private or deleted. 429 and 5xx: try again later.
                return $status >= 400 && $status < 500 && $status !== 429 ? false : null;
            }
            $data = Json::decodeIfJson((string)$response->getBody());

            return is_array($data) ? $data : null;
        } catch (Throwable $e) {
            Craft::warning("Couldn’t fetch {$url}: {$e->getMessage()}", __METHOD__);

            return null;
        }
    }

    /**
     * @param array<string, mixed> $answer
     * @return array<string, string|int>
     */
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

    /** @param array{details: ?array<string, mixed>, fetchedAt: ?string, failed: bool} $row */
    private static function isStale(array $row): bool
    {
        if ($row['fetchedAt'] === null) {
            return true;
        }
        try {
            $due = (new DateTime($row['fetchedAt'], new \DateTimeZone('UTC')))->add(new \DateInterval($row['failed'] ? self::RETRY_AFTER : self::REFRESH_AFTER));
        } catch (Throwable) {
            return true;
        }

        return $due < new DateTime('now', new \DateTimeZone('UTC'));
    }

    /** @return array{details: ?array<string, mixed>, fetchedAt: ?string, failed: bool}|false */
    private function row(string $key): array|false
    {
        if (!array_key_exists($key, $this->rows)) {
            $row = (new Query())->select(['details', 'fetchedAt', 'failed'])->from(Table::VIDEOS)->where(['videoKey' => $key])->one();
            $this->rows[$key] = $row ? self::fromRow($row) : false;
        }

        return $this->rows[$key];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{details: ?array<string, mixed>, fetchedAt: ?string, failed: bool}
     */
    private static function fromRow(array $row): array
    {
        $details = is_string($row['details']) ? Json::decodeIfJson($row['details']) : $row['details'];

        return [
            'details' => is_array($details) ? $details : null,
            'fetchedAt' => $row['fetchedAt'] !== null ? (string)$row['fetchedAt'] : null,
            'failed' => (bool)$row['failed'],
        ];
    }

    /** @param array<string, mixed>|null $details */
    private function store(string $key, ?array $details, bool $failed): void
    {
        $now = Db::prepareDateForDb(new DateTime());
        Db::upsert(Table::VIDEOS, [
            'videoKey' => $key,
            // Craft encodes arrays for JSON columns.
            'details' => $details,
            'fetchedAt' => $now,
            'failed' => $failed,
        ]);
        unset($this->rows[$key]);
    }
}
