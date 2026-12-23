<?php

namespace livehand\seo\services;

use Craft;
use craft\db\Query;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\Queue;
use DateTime;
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
 * or job runs and sent at its end, in a separate job per site. What
 * IndexNow can't take then is sent again later, together.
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

    /**
     * Notices which wait to be sent again are in Table::STATE, each under
     * this name with its site's ID and a hash of its address. They're due at
     * their dateUpdated, and as old as their dateCreated.
     */
    private const WAITING = 'ping:';

    /** After a failure, wait as long as a notice has waited already, within these limits. Give up after a day. */
    private const RETRY_SECONDS = [300, 3600];
    private const GIVE_UP_SECONDS = 86400;

    /** Submissions kept in the log. */
    private const LOG_KEEP = 50;

    private int $collecting = 0;

    /** @var array<int, array<string, true>> URLs to send, by site ID */
    private array $pending = [];

    private bool $flushRegistered = false;

    /** IndexNow didn't answer the last request at all. */
    private bool $isDown = false;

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
     * Sends URLs of one site. Never throws: a site must keep working
     * whatever the endpoint does.
     *
     * @param list<string> $urls
     */
    public function submit(int $siteId, array $urls): void
    {
        $missed = $this->send($siteId, $urls);
        if ($missed === []) {
            return;
        }
        $dates = ['dateCreated' => Db::prepareDateForDb(new DateTime()), 'dateUpdated' => $this->tryAgainIn(0)];
        foreach ($missed as $url) {
            Db::upsert(Table::STATE, ['name' => self::WAITING . "{$siteId}:u" . md5($url), 'value' => $url] + $dates, $dates);
        }
    }

    /** Sends the notices which are due again, of all sites. */
    public function submitWaiting(): void
    {
        $now = Db::prepareDateForDb(new DateTime());
        $rows = (new Query())
            ->select(['id', 'name', 'value', 'dateCreated'])
            ->from(Table::STATE)
            ->where(['and', self::isWaiting(), ['<=', 'dateUpdated', $now]])
            ->orderBy(['id' => SORT_ASC])
            ->limit(Protocol::MAX_URLS)
            ->all();
        $bySite = [];
        foreach ($rows as $row) {
            $bySite[(int)explode(':', (string)$row['name'])[1]][] = $row;
        }

        $this->isDown = false;
        foreach ($bySite as $siteId => $notices) {
            $urls = array_map(static fn(array $notice): string => (string)$notice['value'], $notices);
            $missed = array_fill_keys($this->isDown ? $urls : $this->send($siteId, $urls), true);
            $done = $again = [];
            $oldest = 0;
            foreach ($notices as $notice) {
                $age = time() - (int)strtotime("{$notice['dateCreated']} UTC");
                if (isset($missed[$notice['value']]) && $age < self::GIVE_UP_SECONDS) {
                    $again[] = (int)$notice['id'];
                    $oldest = max($oldest, $age);
                } else {
                    $done[] = (int)$notice['id'];
                }
            }
            // A page can have changed again while this was sent: that's due later.
            foreach (array_chunk($done, 500) as $ids) {
                Db::delete(Table::STATE, ['and', ['id' => $ids], ['<=', 'dateUpdated', $now]]);
            }
            $next = $again !== [] ? $this->tryAgainIn($oldest) : null;
            foreach (array_chunk($again, 500) as $ids) {
                Db::update(Table::STATE, ['dateUpdated' => $next], ['id' => $ids], [], false);
            }
        }
        if (count($rows) === Protocol::MAX_URLS) {
            Queue::push(new SubmitIndexNow());
        }
    }

    /** Queues a job for notices whose job never came (see Schedule::catchUp()). */
    public function catchUp(): void
    {
        $since = Db::prepareDateForDb(new DateTime('-10 minutes'));
        if ((new Query())->from(Table::STATE)->where(['and', self::isWaiting(), ['<', 'dateUpdated', $since]])->exists()) {
            Queue::push(new SubmitIndexNow());
        }
    }

    /** @return array<int, mixed> */
    private static function isWaiting(): array
    {
        return ['like', 'name', self::WAITING . '%', false];
    }

    /**
     * When notices this old are due again, as stored. All which are due in
     * the same five minutes share a job, however long IndexNow is down.
     */
    private function tryAgainIn(int $age): string
    {
        [$least, $most] = self::RETRY_SECONDS;
        $at = (int)(ceil((time() + max($least, min($most, $age))) / $least) * $least);
        $due = Db::prepareDateForDb(new DateTime("@{$at}"));
        if (!(new Query())->from(Table::STATE)->where(['and', self::isWaiting(), ['dateUpdated' => $due]])->exists()) {
            Queue::push(new SubmitIndexNow(), null, $at - time());
        }

        return (string)$due;
    }

    /**
     * Sends URLs of one site and logs each request's outcome.
     *
     * @param list<string> $urls
     * @return list<string> those IndexNow couldn't take now: no answer, too busy, or broken on its side
     */
    private function send(int $siteId, array $urls): array
    {
        $site = Craft::$app->getSites()->getSiteById($siteId, true);
        $key = $this->key();
        if ($site === null || $key === null || !$this->isActive()) {
            return [];
        }
        $baseUrl = $site->getBaseUrl();
        if ($baseUrl === null) {
            return [];
        }

        $missed = [];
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
            $this->isDown = $status === null;
            if ($status === null || $status === 429 || $status >= 500) {
                array_push($missed, ...$request['urlList']);
            }
        }

        return $missed;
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
