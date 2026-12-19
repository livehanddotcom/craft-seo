<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use livehand\seo\db\Table;

/**
 * Small facts about the stored pages, by name: the site addresses they were
 * made with (see services\SiteState). In the database, not the cache, so a
 * copy of it taken to another environment brings them along.
 */
class m261226_000000_state extends Migration
{
    /** @return array<string, mixed> */
    public static function columns(Migration $migration): array
    {
        return [
            'id' => $migration->primaryKey(),
            'name' => $migration->string(50)->notNull(),
            'value' => $migration->mediumText()->notNull(), // JSON
            'dateCreated' => $migration->dateTime()->notNull(),
            'dateUpdated' => $migration->dateTime()->notNull(),
            'uid' => $migration->uid(),
        ];
    }

    public static function createIndexes(Migration $migration): void
    {
        $migration->createIndex(null, Table::STATE, ['name'], true);
    }

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(Table::STATE)) {
            $this->createTable(Table::STATE, self::columns($this));
            self::createIndexes($this);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Table::STATE);

        return true;
    }
}
