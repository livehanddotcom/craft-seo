<?php

namespace livehand\seo\helpers;

use Craft;
use craft\db\Query;
use craft\queue\Queue as CraftQueue;
use livehand\seo\Plugin;
use RuntimeException;

/**
 * The plugin's background jobs, when the plugin itself is being turned off.
 */
final class Jobs
{
    private const NAMESPACE = 'livehand\\seo\\jobs\\';

    /** Whether the plugin is there to run its jobs: not disabled or uninstalled. */
    public static function canRun(): bool
    {
        return Craft::$app->getPlugins()->getPlugin('livehand-seo') !== null;
    }

    /** The plugin, for a job that's about to run. It fails with a clear reason if the plugin isn't there. */
    public static function plugin(): Plugin
    {
        return self::canRun() ? Plugin::getInstance() : throw new RuntimeException('LiveHand SEO is disabled. Retry this job once it’s enabled.');
    }

    /**
     * A job's description. Craft asks for it when it runs the job, also
     * while the plugin is disabled (a job queued just before, or Craft's
     * `disabledPlugins` setting). Its translations aren't registered then,
     * and an exception here would stop the whole queue run, with everyone
     * else's jobs in it. The job itself then fails on its own, and can be
     * retried once the plugin is back.
     *
     * @param array<string, mixed> $params
     */
    public static function describe(string $message, array $params = []): string
    {
        $i18n = Craft::$app->getI18n();

        return isset($i18n->translations['livehand-seo'])
            ? Craft::t('livehand-seo', $message, $params)
            : $i18n->format($message, $params, 'en');
    }

    /**
     * Takes every job of the plugin off Craft's queue, failed ones
     * included. Other queue drivers (Redis, SQS…) can't be searched: theirs
     * fail when they run.
     *
     * @return int how many were removed
     */
    public static function releaseAll(): int
    {
        $queue = Craft::$app->getQueue();
        if (!$queue instanceof CraftQueue) {
            return 0;
        }

        $ids = [];
        // The job column is binary, so it's matched here and not in SQL.
        foreach ((new Query())->select(['id', 'job'])->from($queue->tableName)->each(500, $queue->db) as $row) {
            $job = is_resource($row['job']) ? (string)stream_get_contents($row['job']) : (string)$row['job'];
            if (self::isOurs($job)) {
                $ids[] = (string)$row['id'];
            }
        }
        foreach ($ids as $id) {
            $queue->release($id);
        }

        return count($ids);
    }

    /**
     * Which of these jobs Craft's queue still has as failed: not those
     * somebody has retried or released since.
     *
     * @param list<string> $ids
     * @return list<string>|null null when the queue can't be asked (Redis, SQS…)
     */
    public static function stillFailed(array $ids): ?array
    {
        $queue = Craft::$app->getQueue();
        if (!$queue instanceof CraftQueue) {
            return null;
        }

        return $ids === [] ? [] : array_map('strval', (new Query())
            ->select(['id'])
            ->from($queue->tableName)
            ->where(['id' => $ids, 'fail' => true])
            ->column($queue->db));
    }

    /** Whether a serialized job is one of the plugin's. */
    private static function isOurs(string $job): bool
    {
        return preg_match('/^O:\d+:"' . preg_quote(self::NAMESPACE, '/') . '/', $job) === 1;
    }
}
