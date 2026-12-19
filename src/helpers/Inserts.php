<?php

namespace livehand\seo\helpers;

use Craft;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use yii\db\Exception as DbException;
use yii\db\ExpressionInterface;

/**
 * Collects the rows written while many pages are stored at once, and
 * writes them in a few multi-row statements per table instead of one per
 * page. Storing a page writes up to four tables (document, sitemap row,
 * dependencies, findings); a full refresh of half a million pages spent
 * most of its time on single-row statements.
 *
 * Within collect(), deletes run first, then inserts and upserts. Each page
 * is stored once per batch, so a page's delete never needs to follow its
 * own insert. Outside collect(), each call writes straight away.
 */
final class Inserts
{
    /** Rows per statement: documents run to a few KB each. */
    private const ROWS_PER_STATEMENT = 100;

    /** Conditions per DELETE. */
    private const DELETES_PER_STATEMENT = 200;

    /**
     * @var array<string, array{table: string, columns: list<string>, rows: list<list<mixed>>, key: list<string>|null, update: list<string>|null}>|null
     *     key: unique columns for an upsert (null for a plain insert, [] for one that skips duplicates); update: columns an upsert updates (null for all)
     */
    private static ?array $pending = null;

    /** @var array<string, list<array<string, mixed>>> conditions to delete, by table */
    private static array $deletes = [];

    /** @var array<string, callable(): void> what to run once the rows are written, by key */
    private static array $after = [];

    /**
     * Runs $work with writes collected, then writes them. If $work throws,
     * nothing collected is written.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function collect(callable $work): mixed
    {
        if (self::$pending !== null) {
            return $work(); // already collecting: the outer call writes
        }

        self::$pending = [];
        self::$deletes = [];
        self::$after = [];
        try {
            $result = $work();
            $pending = self::$pending;
            $deletes = self::$deletes;
            $after = self::$after;
        } finally {
            self::$pending = null;
            self::$deletes = [];
            self::$after = [];
        }
        self::write($deletes, $pending);
        foreach ($after as $callback) {
            $callback();
        }

        return $result;
    }

    /**
     * Runs $callback once the collected rows are written (straight away
     * outside collect()): clearing a cache, say, so nothing is cached from
     * before the rows are there. Callbacks with the same $key run once.
     *
     * @param callable(): void $callback
     */
    public static function afterWrite(string $key, callable $callback): void
    {
        if (self::$pending === null) {
            $callback();
            return;
        }

        self::$after[$key] ??= $callback;
    }

    /**
     * Inserts $row into $table, now or when collect() finishes.
     *
     * @param array<string, mixed> $row
     */
    public static function add(string $table, array $row): void
    {
        if (self::$pending === null) {
            Db::insert($table, $row);
            return;
        }

        self::queue($table, $row, null, null);
    }

    /**
     * Inserts $rows, now or when collect() finishes.
     *
     * @param list<string> $columns
     * @param list<list<mixed>> $rows
     * @param bool $ignoreDuplicates skip rows a unique key already has, as
     *     when two requests store the same page at once
     */
    public static function addMany(string $table, array $columns, array $rows, bool $ignoreDuplicates = false): void
    {
        if (self::$pending === null) {
            if ($rows !== []) {
                self::insertMany($table, $columns, $rows, $ignoreDuplicates);
            }
            return;
        }

        foreach ($rows as $row) {
            // An empty key marks rows whose duplicates are skipped.
            self::queue($table, array_combine($columns, $row), $ignoreDuplicates ? [] : null, null);
        }
    }

    /**
     * Inserts $row, or updates the row with the same $key, now or when
     * collect() finishes. New rows get dateCreated and a uid, as Craft's
     * upserts give them; every written row gets dateUpdated.
     *
     * @param array<string, mixed> $row every column a new row needs
     * @param list<string> $key the table's unique columns that identify the row
     * @param list<string>|null $update the columns to update when the row
     *     exists (dateUpdated is added); null for all of $row
     */
    public static function upsert(string $table, array $row, array $key, ?array $update = null): void
    {
        if (self::$pending === null) {
            Db::upsert($table, $row, $update === null ? true : array_intersect_key($row, array_flip($update)));
            return;
        }

        self::queue($table, $row, $key, $update);
    }

    /**
     * Deletes the rows matching $condition (column => value pairs, values
     * may be lists), now or when collect() finishes.
     *
     * @param array<string, mixed> $condition
     */
    public static function delete(string $table, array $condition): void
    {
        if (self::$pending === null) {
            Db::delete($table, $condition);
            return;
        }

        self::$deletes[$table][] = $condition;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>|null $key
     * @param list<string>|null $update
     */
    private static function queue(string $table, array $row, ?array $key, ?array $update): void
    {
        $columns = array_keys($row);
        $group = $table . '|' . implode(',', $columns) . '|' . ($key === null ? '' : implode(',', $key) . '|' . implode(',', $update ?? ['*']));
        self::$pending[$group] ??= ['table' => $table, 'columns' => $columns, 'rows' => [], 'key' => $key, 'update' => $update];
        self::$pending[$group]['rows'][] = array_values($row);
    }

    /**
     * @param array<string, list<array<string, mixed>>> $deletes
     * @param array<string, array{table: string, columns: list<string>, rows: list<list<mixed>>, key: list<string>|null, update: list<string>|null}> $pending
     */
    private static function write(array $deletes, array $pending): void
    {
        foreach ($deletes as $table => $conditions) {
            foreach (array_chunk($conditions, self::DELETES_PER_STATEMENT) as $chunk) {
                self::retryOnDeadlock(static fn() => Db::delete($table, count($chunk) === 1 ? $chunk[0] : ['or', ...$chunk]));
            }
        }

        foreach ($pending as $group) {
            foreach (array_chunk($group['rows'], self::ROWS_PER_STATEMENT) as $rows) {
                self::retryOnDeadlock(static fn() => $group['key'] === null || $group['key'] === []
                    ? self::insertMany($group['table'], $group['columns'], $rows, $group['key'] === [])
                    : self::upsertMany($group['table'], $group['columns'], $rows, $group['key'], $group['update']));
            }
        }
    }

    /** Tries a statement again when the database broke a deadlock by cancelling it. */
    private const DEADLOCK_TRIES = 4;

    /**
     * Runs one statement, again if the database cancelled it to break a
     * deadlock. Queue workers sharing a refresh (see RefreshDocuments::
     * queue()) write different pages, but multi-row writes can still lock
     * neighbouring index entries in each other's way. Outside a
     * transaction each statement stands alone, so nothing else is undone.
     */
    private static function retryOnDeadlock(callable $statement): void
    {
        for ($try = 1; ; $try++) {
            try {
                $statement();

                return;
            } catch (DbException $e) {
                // In a transaction, the database undid all of it: only the caller can retry.
                if ($try >= self::DEADLOCK_TRIES || !self::isDeadlock($e) || Craft::$app->getDb()->getTransaction() !== null) {
                    throw $e;
                }
                usleep(random_int(10_000, 50_000) * $try);
            }
        }
    }

    /** MySQL 1213 (deadlock) and 1205 (lock wait timeout); PostgreSQL 40P01 and 40001. */
    private static function isDeadlock(DbException $e): bool
    {
        $info = $e->errorInfo;

        return in_array($info[1] ?? null, [1213, 1205], true)
            || in_array($info[0] ?? null, ['40P01', '40001'], true);
    }

    /**
     * One multi-row upsert: INSERT … ON DUPLICATE KEY UPDATE on MySQL,
     * INSERT … ON CONFLICT … DO UPDATE on PostgreSQL.
     *
     * @param list<string> $columns
     * @param list<list<mixed>> $rows
     * @param list<string> $key
     * @param list<string>|null $update
     */
    private static function upsertMany(string $table, array $columns, array $rows, array $key, ?array $update): void
    {
        $db = Craft::$app->getDb();
        $update ??= array_values(array_diff($columns, $key));
        self::addAuditColumns($table, $columns, $rows);
        if (in_array('dateUpdated', $columns, true) && !in_array('dateUpdated', $update, true)) {
            $update[] = 'dateUpdated';
        }

        $params = [];
        $sql = self::insertSql($table, $columns, $rows, $params);
        $quote = static fn(string $column): string => $db->quoteColumnName($column);
        if ($db->getIsPgsql()) {
            $sql .= ' ON CONFLICT (' . implode(', ', array_map($quote, $key)) . ') DO UPDATE SET '
                . implode(', ', array_map(static fn(string $c): string => $quote($c) . ' = EXCLUDED.' . $quote($c), $update));
        } else {
            $sql .= ' ON DUPLICATE KEY UPDATE '
                . implode(', ', array_map(static fn(string $c): string => $quote($c) . ' = VALUES(' . $quote($c) . ')', $update));
        }
        $db->createCommand($sql, $params)->execute();
    }

    /**
     * @param list<string> $columns
     * @param list<list<mixed>> $rows
     */
    private static function insertMany(string $table, array $columns, array $rows, bool $ignoreDuplicates = false): void
    {
        self::addAuditColumns($table, $columns, $rows);
        $params = [];
        $db = Craft::$app->getDb();
        $sql = self::insertSql($table, $columns, $rows, $params);
        if ($ignoreDuplicates) {
            // Not INSERT IGNORE, which hides other errors too.
            $first = $db->quoteColumnName($columns[0]);
            $sql .= $db->getIsPgsql() ? ' ON CONFLICT DO NOTHING' : " ON DUPLICATE KEY UPDATE {$first} = {$first}";
        }
        $db->createCommand($sql, $params)->execute();
    }

    /**
     * dateCreated, dateUpdated and uid, where the table has them and the
     * rows don't, as Craft's own inserts and upserts set them.
     *
     * @param list<string> $columns
     * @param list<list<mixed>> $rows
     */
    private static function addAuditColumns(string $table, array &$columns, array &$rows): void
    {
        $schema = Craft::$app->getDb()->getTableSchema($table);
        $now = Db::prepareDateForDb(new DateTime());
        foreach (['dateCreated', 'dateUpdated', 'uid'] as $audit) {
            if ($schema?->getColumn($audit) === null || in_array($audit, $columns, true)) {
                continue;
            }
            $columns[] = $audit;
            foreach ($rows as &$row) {
                $row[] = $audit === 'uid' ? StringHelper::UUID() : $now;
            }
            unset($row);
        }
    }

    /**
     * A multi-row INSERT with every value bound. Yii's batchInsert() writes
     * plain values into the SQL and binds only JSON: on PostgreSQL a value
     * ending in a backslash ('a \') then reads to PDO's placeholder scanner
     * (PHP 8.3 and older) as an escaped quote, the rest of the statement as
     * one string, and the JSON placeholders as missing.
     *
     * @param list<string> $columns
     * @param list<list<mixed>> $rows
     * @param array<string, mixed> $params filled with the bound values
     */
    private static function insertSql(string $table, array $columns, array $rows, array &$params): string
    {
        $db = Craft::$app->getDb();
        $builder = $db->getQueryBuilder();
        $schema = $db->getTableSchema($table);
        $tuples = [];
        foreach ($rows as $row) {
            $values = [];
            foreach (array_values($row) as $i => $value) {
                // As Yii types them: JSON columns become expressions, booleans and the like are cast.
                $column = $schema?->getColumn($columns[$i]);
                if ($column !== null) {
                    $value = $column->dbTypecast($value);
                }
                if ($value instanceof ExpressionInterface) {
                    $values[] = $builder->buildExpression($value, $params);
                } else {
                    $name = ':iv' . count($params);
                    $params[$name] = $value;
                    $values[] = $name;
                }
            }
            $tuples[] = '(' . implode(', ', $values) . ')';
        }

        return 'INSERT INTO ' . $db->quoteTableName($table)
            . ' (' . implode(', ', array_map(static fn(string $c): string => $db->quoteColumnName($c), $columns)) . ')'
            . ' VALUES ' . implode(', ', $tuples);
    }
}
