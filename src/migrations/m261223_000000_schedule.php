<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use craft\db\Table as CraftTable;
use livehand\seo\db\Table;

/**
 * Pages that change later without a save (see services\Schedule): a sale
 * that starts or ends, a future post date. Held in the cache before, where
 * a cache clear lost them.
 */
class m261223_000000_schedule extends Migration
{
    /** @return array<string, mixed> */
    public static function columns(Migration $migration): array
    {
        return [
            'id' => $migration->primaryKey(),
            'elementId' => $migration->integer()->notNull(),
            'siteId' => $migration->integer()->notNull(),
            // When to refresh the page: a minute slot, shared by every page due then.
            'refreshAt' => $migration->dateTime(),
            // An IndexNow ping waits for the page to go live (its post date).
            'pingHeld' => $migration->boolean()->notNull()->defaultValue(false),
            'dateCreated' => $migration->dateTime()->notNull(),
            'dateUpdated' => $migration->dateTime()->notNull(),
            'uid' => $migration->uid(),
        ];
    }

    public static function createIndexes(Migration $migration): void
    {
        $migration->createIndex(null, Table::SCHEDULE, ['elementId', 'siteId'], true);
        $migration->createIndex(null, Table::SCHEDULE, ['refreshAt']);
    }

    public static function addForeignKeys(Migration $migration): void
    {
        $migration->addForeignKey(null, Table::SCHEDULE, ['elementId'], CraftTable::ELEMENTS, ['id'], 'CASCADE');
        $migration->addForeignKey(null, Table::SCHEDULE, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
    }

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(Table::SCHEDULE)) {
            $this->createTable(Table::SCHEDULE, self::columns($this));
            self::createIndexes($this);
            self::addForeignKeys($this);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Table::SCHEDULE);

        return true;
    }
}
