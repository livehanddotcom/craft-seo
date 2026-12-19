<?php

namespace livehand\seo\services;

use Craft;
use craft\db\Query;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\Queue;
use DateTimeInterface;
use livehand\seo\db\Table;
use livehand\seo\engine\Sitemap\IndexNow as Protocol;
use livehand\seo\events\SubmitIndexNowEvent;
use livehand\seo\Feature;
use livehand\seo\helpers\SiteContexts;
use livehand\seo\jobs\SubmitIndexNow;
use livehand\seo\Plugin;
use Throwable;
use yii\base\Application;
use yii\base\Component;
use yii\queue\cli\Queue as CliQueue;

/**
 * IndexNow: tells Bing, Yandex and the other participating search engines
 * which pages changed, so they recrawl them soon.
 *
 * What's sent: pages that are new in the sitemap or whose own content
 * changed, from a save (ResolveDocuments, or a page resolved on its first
 * view), and pages that left the sitemap after a save or because they were
 * deleted. Never what a bulk refresh changes (a defaults change, a plugin
 * update, the first build after installing), which would send every page.
 * Only pages whose content changed in the last day are sent, so building a
 * page for the first time long after it was last edited doesn't count.
 *
 * Only in production, with a valid key. URLs are collected while a request
 * or job runs and sent at its end, in a separate job per site.
 */
class IndexNow extends Component
{
    /**
     * @event SubmitIndexNowEvent Before each request is sent. Set its
     * statusCode to answer it yourself instead.
     */
    public const EVENT_BEFORE_SUBMIT = 'beforeSubmit';

    /** Pages whose content last changed longer ago than this aren't sent. */
    public const RECENT_SECONDS = 86400;

    /** Submissions kept in the log. */
    private const LOG_KEEP = 50;

    private int $collecting = 0;

    /** @var array<int, array<string, true>> URLs to send, by site ID */
    private array $pending = [];

    private bool $flushRegistered = false;

    /** The key, from the setting (a key or an environment variable), or null when none or not valid. */
    public function key(): ?string
    {
        $setting = trim(Plugin::getInstance()->getSettings()->indexNowKey);
        if ($setting === '' || !Plugin::getInstance()->hasFeature(Feature::IndexNow)) {
            return null;
        }
        $key = App::parseEnv($setting);

        return is_string($key) && Protocol::isValidKey($key) ? $key : null;
    }

    public function isActive(): bool
    {
        return $this->key() !== null && SiteContexts::isProduction();
    }

    /** Why nothing is sent, or null when submissions are on. */
    public function inactiveReason(): ?string
    {
        $setting = trim(Plugin::getInstance()->getSettings()->indexNowKey);
        if ($setting === '') {
            return Craft::t('livehand-seo', 'Off: no key is set in the plugin settings.');
        }
        if ($this->key() === null) {
            return str_starts_with($setting, '$')
                ? Craft::t('livehand-seo', 'Off: the environment variable {name} isn’t set, or isn’t a valid key.', ['name' => $setting])
                : Craft::t('livehand-seo', 'Off: the key isn’t valid.');
        }
        if (!SiteContexts::isProduction()) {
            return Craft::t('livehand-seo', 'Off outside production. Submissions start when this environment is production.');
        }

        return null;
    }

    /**
     * Runs $work with page changes collected for sending (saves; see the
     * class comment).
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function collecting(callable $work): mixed
    {
        $this->collecting++;
        try {
            return $work();
        } finally {
            $this->collecting--;
        }
    }

    /** Whether page changes are being collected for sending right now. */
    public function isCollecting(): bool
    {
        return $this->collecting > 0;
    }

    /** A page is new in the sitemap, or its content changed. */
    public function pageChanged(int $siteId, string $url, DateTimeInterface $contentChangedAt): void
    {
        if ($this->collecting > 0 && time() - $contentChangedAt->getTimestamp() <= self::RECENT_SECONDS) {
            $this->add($siteId, $url);
        }
    }

    /**
     * A page left the sitemap. Deleting it ($deleted) always counts;
     * otherwise only during a save.
     */
    public function pageRemoved(int $siteId, string $url, bool $deleted = false): void
    {
        if ($deleted || $this->collecting > 0) {
            $this->add($siteId, $url);
        }
    }

    private function add(int $siteId, string $url): void
    {
        if (!$this->isActive()) {
            return;
        }
        $this->pending[$siteId][$url] = true;
        if (!$this->flushRegistered) {
            $this->flushRegistered = true;
            Craft::$app->on(Application::EVENT_AFTER_REQUEST, fn() => $this->flush());
            // A queue worker never ends its request: send after each loop.
            Craft::$app->getQueue()->on(CliQueue::EVENT_WORKER_LOOP, fn() => $this->flush());
        }
    }

    /** Queues the collected URLs: a job per site (and per 10,000 URLs). */
    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as $siteId => $urls) {
            foreach (array_chunk(array_keys($urls), Protocol::MAX_URLS) as $chunk) {
                Queue::push(new SubmitIndexNow(['siteId' => $siteId, 'urls' => $chunk]));
            }
        }
    }

    /**
     * Sends URLs of one site and logs each request's outcome. Never throws:
     * a site must keep working whatever the endpoint does.
     *
     * @param list<string> $urls
     */
    public function submit(int $siteId, array $urls): void
    {
        $site = Craft::$app->getSites()->getSiteById($siteId, true);
        $key = $this->key();
        if ($site === null || $key === null || !$this->isActive()) {
            return;
        }
        $baseUrl = $site->getBaseUrl();
        if ($baseUrl === null) {
            return;
        }

        foreach (Protocol::requests($key, Protocol::keyLocation($baseUrl, $key), $urls) as $request) {
            $status = null;
            $message = '';
            try {
                $event = new SubmitIndexNowEvent(['site' => $site, 'request' => $request]);
                $this->trigger(self::EVENT_BEFORE_SUBMIT, $event);
                $status = $event->statusCode ?? Craft::createGuzzleClient(['timeout' => 15, 'connect_timeout' => 5])
                    ->post(Protocol::ENDPOINT, ['json' => $request, 'http_errors' => false])
                    ->getStatusCode();
                ['ok' => $ok, 'message' => $message] = Protocol::outcome($status);
            } catch (Throwable $e) {
                $ok = false;
                $message = 'Couldn’t reach IndexNow: ' . $e->getMessage();
            }
            if (!$ok) {
                Craft::warning("IndexNow ({$site->handle}): {$message}", __METHOD__);
            }
            $this->log($siteId, $request['urlList'], $status, $ok, $message);
        }
    }

    /**
     * The latest submissions, newest first.
     *
     * @return list<array{siteId: int|null, urlCount: int, firstUrl: string|null, statusCode: int|null, ok: bool, message: string, dateCreated: string}>
     */
    public function recent(int $limit = 10): array
    {
        $rows = (new Query())
            ->select(['siteId', 'urlCount', 'firstUrl', 'statusCode', 'ok', 'message', 'dateCreated'])
            ->from(Table::INDEXNOW_LOG)
            ->orderBy(['id' => SORT_DESC])
            ->limit($limit)
            ->all();

        return array_map(static fn(array $row): array => [
            'siteId' => $row['siteId'] !== null ? (int)$row['siteId'] : null,
            'urlCount' => (int)$row['urlCount'],
            'firstUrl' => $row['firstUrl'] !== null ? (string)$row['firstUrl'] : null,
            'statusCode' => $row['statusCode'] !== null ? (int)$row['statusCode'] : null,
            'ok' => (bool)$row['ok'],
            'message' => (string)$row['message'],
            'dateCreated' => (string)$row['dateCreated'],
        ], $rows);
    }

    /** @param list<string> $urls */
    private function log(int $siteId, array $urls, ?int $status, bool $ok, string $message): void
    {
        try {
            Db::insert(Table::INDEXNOW_LOG, [
                'siteId' => $siteId,
                'urlCount' => count($urls),
                'firstUrl' => isset($urls[0]) ? mb_substr($urls[0], 0, 255) : null,
                'statusCode' => $status,
                'ok' => $ok,
                'message' => mb_substr($message, 0, 255),
            ]);
            $keepFrom = (new Query())->select(['id'])->from(Table::INDEXNOW_LOG)
                ->orderBy(['id' => SORT_DESC])->offset(self::LOG_KEEP - 1)->limit(1)->scalar();
            if ($keepFrom !== false && $keepFrom !== null) {
                Db::delete(Table::INDEXNOW_LOG, ['<', 'id', (int)$keepFrom]);
            }
        } catch (Throwable $e) {
            Craft::warning('Couldn’t log an IndexNow submission: ' . $e->getMessage(), __METHOD__);
        }
    }
}
