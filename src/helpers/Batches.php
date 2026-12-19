<?php

namespace livehand\seo\helpers;

use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\db\ElementQuery;
use Generator;

/**
 * Goes through big query results a batch at a time, with memory that stays
 * flat.
 *
 * Yii's each() and batch() don't do that on MySQL: PDO buffers the whole
 * result when the query runs, so on a site with 100,000 entries in five
 * sites, `$query->each(100)` loads half a million rows before the first
 * one is handed over. (Craft streams only when `useUnbufferedConnections`
 * is on, which it isn't by default.) These run a query per batch instead.
 */
final class Batches
{
    /**
     * Rows of $query, in batches of $size by ascending $key (a unique,
     * selected column). The query's own order and limit are replaced.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public static function rows(Query $query, string $key = 'id', int $size = 1000): Generator
    {
        $last = null;
        do {
            $batch = (clone $query)
                ->andWhere($last === null ? [] : ['>', $key, $last])
                ->orderBy([$key => SORT_ASC])
                ->limit($size)
                ->all();
            foreach ($batch as $row) {
                yield $row;
            }
            $last = $batch !== [] ? end($batch)[$key] : null;
        } while (count($batch) === $size);
    }

    /**
     * Elements of $query, $size element IDs at a time, with every row the
     * query returns for them (all sites, with `site('*')->unique(false)`).
     *
     * The IDs come from the elements table alone, walking its primary key.
     * Asking the element query for them would join elements_sites and sort
     * every row: about ten seconds per query with 100,000 entries in five
     * sites, before the first element.
     *
     * @return Generator<int, ElementInterface>
     */
    public static function elements(ElementQuery $query, int $size = 100): Generator
    {
        $candidates = (new Query())
            ->select(['id'])
            ->from(Table::ELEMENTS)
            ->where(['type' => $query->elementType, 'dateDeleted' => null]);
        if ($query->drafts === false) {
            $candidates->andWhere(['draftId' => null]);
        }
        if ($query->revisions === false) {
            $candidates->andWhere(['revisionId' => null]);
        }

        $last = 0;
        do {
            $chunk = array_map('intval', (clone $candidates)
                ->andWhere(['>', 'id', $last])
                ->orderBy(['id' => SORT_ASC])
                ->limit($size)
                ->column());
            if ($chunk === []) {
                break;
            }
            // The query's own conditions (sites, status, …) still apply.
            foreach ((clone $query)->id($chunk)->all() as $element) {
                yield $element;
            }
            $last = (int)end($chunk);
        } while (count($chunk) === $size);
    }
}
