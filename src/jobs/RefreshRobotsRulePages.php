<?php

namespace livehand\seo\jobs;

use Craft;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\queue\BaseJob;
use livehand\seo\db\Table;
use livehand\seo\engine\Crawl\RobotsHeaderRules;
use livehand\seo\engine\Document\Robots;
use livehand\seo\helpers\Jobs;
use livehand\seo\Plugin;

/**
 * After the robots header rules change, refreshes the pages whose address
 * a changed rule for every crawler matches (or matched), and only those:
 * reading each stored page's address is far cheaper than resolving it.
 * When the change shows or hides a page, its other languages too: they
 * link to it (hreflang) only while it's indexable.
 * Continues in a new job past PAGES_PER_JOB pages.
 */
class RefreshRobotsRulePages extends BaseJob
{
    /** @var list<array<string, mixed>> the rules before the change, in order */
    public array $before = [];

    /** @var list<array<string, mixed>> the rules after it */
    public array $after = [];

    /** Where the previous job stopped: (siteId, elementId) after which to go on. */
    public int $afterSiteId = 0;
    public int $afterElementId = 0;

    private const WINDOW = 1000;
    private const PAGES_PER_JOB = 50000;

    public function execute($queue): void
    {
        $before = RobotsHeaderRules::fromArray($this->before);
        $after = RobotsHeaderRules::fromArray($this->after);
        $sites = Craft::$app->getSites();
        $documents = Plugin::getInstance()->getDocuments();
        $siteId = $this->afterSiteId;
        $elementId = $this->afterElementId;
        $read = 0;

        while ($read < self::PAGES_PER_JOB) {
            $rows = (new Query())
                ->select(['d.elementId', 'd.siteId', 'es.uri'])
                ->from(['d' => Table::DOCUMENTS])
                ->innerJoin(['es' => CraftTable::ELEMENTS_SITES], '[[es.elementId]] = [[d.elementId]] AND [[es.siteId]] = [[d.siteId]]')
                ->where(['or', ['>', 'd.siteId', $siteId], ['and', ['d.siteId' => $siteId], ['>', 'd.elementId', $elementId]]])
                ->orderBy(['d.siteId' => SORT_ASC, 'd.elementId' => SORT_ASC])
                ->limit(self::WINDOW)
                ->all();
            if ($rows === []) {
                $documents->flushQueued();

                return;
            }
            foreach ($rows as $row) {
                $siteId = (int)$row['siteId'];
                $elementId = (int)$row['elementId'];
                $site = $sites->getSiteById($siteId);
                $paths = $site !== null ? self::paths($site->getBaseUrl(), $row['uri']) : [];
                if ($site !== null && self::affected($before, $after, $paths)) {
                    if (self::changesIndexing($before, $after, $paths)) {
                        $documents->queueInGroup($elementId, $site);
                    } else {
                        $documents->queueOne($elementId, $siteId);
                    }
                }
            }
            $read += count($rows);
            $this->setProgress($queue, 0.5, Craft::t('livehand-seo', '{count} pages read', ['count' => $read]));
        }

        $documents->flushQueued();
        Craft::$app->getQueue()->push(new self([
            'before' => $this->before,
            'after' => $this->after,
            'afterSiteId' => $siteId,
            'afterElementId' => $elementId,
        ]));
    }

    /**
     * The URL paths a page with this URI may be served at, with and
     * without a trailing slash (Craft's addTrailingSlashesToUrls).
     *
     * @return list<string>
     */
    public static function paths(?string $baseUrl, mixed $uri): array
    {
        $base = rtrim((string)(parse_url((string)$baseUrl, PHP_URL_PATH) ?? ''), '/');
        $uri = (string)$uri;
        $path = $uri === '' || $uri === '__home__' ? $base . '/' : $base . '/' . ltrim($uri, '/');

        return array_values(array_unique([$path, rtrim($path, '/') === '' ? '/' : rtrim($path, '/'), rtrim($path, '/') . '/']));
    }

    /** @param list<string> $paths */
    public static function affected(RobotsHeaderRules $before, RobotsHeaderRules $after, array $paths): bool
    {
        foreach ($paths as $path) {
            if (self::forEveryCrawler($before, $path) !== self::forEveryCrawler($after, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the change decides if search engines may index a page here.
     *
     * @param list<string> $paths
     */
    public static function changesIndexing(RobotsHeaderRules $before, RobotsHeaderRules $after, array $paths): bool
    {
        $indexed = static fn(RobotsHeaderRules $rules, string $path): bool => $rules->robotsFor($path, new Robots())[0]->index ?? true;
        foreach ($paths as $path) {
            if ($indexed($before, $path) !== $indexed($after, $path)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{string, string}> the matching rules for every crawler: pattern and directives */
    private static function forEveryCrawler(RobotsHeaderRules $rules, string $path): array
    {
        $matching = [];
        foreach ($rules->matching($path) as $rule) {
            if ($rule->crawler === null) {
                $matching[] = [$rule->pattern, $rule->headerValue()];
            }
        }

        return $matching;
    }

    protected function defaultDescription(): ?string
    {
        return Jobs::describe('Updating pages robots header rules match');
    }
}
