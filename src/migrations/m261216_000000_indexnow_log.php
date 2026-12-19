<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use livehand\seo\db\Table;

/**
 * IndexNow submissions: when, for which site, how many URLs, and what the
 * endpoint answered. The last few are kept (see services\IndexNow).
 */
class m261216_000000_indexnow_log extends Migration
{
    /** @return array<string, mixed> */
    public static function columns(Migration $migration): array
    {
        return [
            'id' => $migration->primaryKey(),
            'siteId' => $migration->integer(),
            'urlCount' => $migration->integer()->notNull(),
            // The first URL sent, to show what a submission was about.
            'firstUrl' => $migration->string(255),
            // Null when the endpoint couldn't be reached.
            'statusCode' => $migration->smallInteger(),
            'ok' => $migration->boolean()->notNull()->defaultValue(false),
            'message' => $migration->string(255)->notNull(),
            'dateCreated' => $migration->dateTime()->notNull(),
            'dateUpdated' => $migration->dateTime()->notNull(),
            'uid' => $migration->uid(),
        ];
    }

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(Table::INDEXNOW_LOG)) {
            $this->createTable(Table::INDEXNOW_LOG, self::columns($this));
            $this->createIndex(null, Table::INDEXNOW_LOG, ['dateCreated']);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Table::INDEXNOW_LOG);

        return true;
    }
}
