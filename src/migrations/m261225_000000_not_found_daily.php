<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use craft\db\Table as CraftTable;
use livehand\seo\db\Table;

/**
 * Daily 404 counts per site, for the 404 log's chart: one row per site
 * and day, kept for NotFoundLog::DAILY_DAYS days. No addresses, no visitors.
 */
class m261225_000000_not_found_daily extends Migration
{
    /** @return array<string, mixed> */
    public static function columns(Migration $migration): array
    {
        return [
            'id' => $migration->primaryKey(),
            'siteId' => $migration->integer()->notNull(),
            'day' => $migration->date()->notNull(),
            'hits' => $migration->integer()->notNull()->defaultValue(0),
            'botHits' => $migration->integer()->notNull()->defaultValue(0), // of hits, by self-declared crawlers
            'dateCreated' => $migration->dateTime()->notNull(),
            'dateUpdated' => $migration->dateTime()->notNull(),
            'uid' => $migration->uid(),
        ];
    }

    public static function createIndexes(Migration $migration): void
    {
        $migration->createIndex(null, Table::NOT_FOUND_DAILY, ['siteId', 'day'], true);
        $migration->createIndex(null, Table::NOT_FOUND_DAILY, ['day']);
    }

    public static function addForeignKeys(Migration $migration): void
    {
        $migration->addForeignKey(null, Table::NOT_FOUND_DAILY, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
    }

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(Table::NOT_FOUND_DAILY)) {
            $this->createTable(Table::NOT_FOUND_DAILY, self::columns($this));
            self::createIndexes($this);
            self::addForeignKeys($this);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Table::NOT_FOUND_DAILY);

        return true;
    }
}
