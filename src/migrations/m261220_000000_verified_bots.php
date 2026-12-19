<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use craft\db\Table as CraftTable;
use craft\helpers\Db;
use livehand\seo\db\Table;

/**
 * Verified crawler visits (see services\BotVerification): a verdict on each
 * daily crawler count, the addresses checked by reverse DNS, and requests
 * waiting for their address to be checked.
 */
class m261220_000000_verified_bots extends Migration
{
    /** BOT_HITS' unique key, the verdict included. */
    public const HIT_KEY = ['siteId', 'day', 'bot', 'kind', 'statusClass', 'verdict'];

    /** @return array<string, mixed> */
    public static function checkColumns(Migration $migration): array
    {
        return [
            'id' => $migration->primaryKey(),
            // HMAC-SHA256 of the address with Craft's security key, so the
            // address can't be read back or guessed from a list.
            'ipHash' => $migration->char(64)->notNull(),
            // The crawler the request claimed to be (its registry token).
            'bot' => $migration->string(64)->notNull(),
            // The address itself, only until it's checked; then null.
            'ip' => $migration->string(45),
            // pending, verified, fake or unchecked.
            'verdict' => $migration->string(12)->notNull(),
            // DNS lookups that couldn't be answered; after a few, unchecked.
            'tries' => $migration->smallInteger()->notNull()->defaultValue(0),
            'checkedAt' => $migration->dateTime(),
            'dateCreated' => $migration->dateTime()->notNull(),
            'dateUpdated' => $migration->dateTime()->notNull(),
            'uid' => $migration->uid(),
        ];
    }

    /** @return array<string, mixed> */
    public static function pendingColumns(Migration $migration): array
    {
        return [
            'id' => $migration->primaryKey(),
            'siteId' => $migration->integer()->notNull(),
            'day' => $migration->date()->notNull(),
            'bot' => $migration->string(64)->notNull(),
            'kind' => $migration->string(16)->notNull(),
            'statusClass' => $migration->smallInteger()->notNull(),
            'ipHash' => $migration->char(64)->notNull(),
            'hits' => $migration->integer()->notNull()->defaultValue(0),
            'lastPath' => $migration->string(255),
            'lastSeenAt' => $migration->dateTime()->notNull(),
            'dateCreated' => $migration->dateTime()->notNull(),
            'dateUpdated' => $migration->dateTime()->notNull(),
            'uid' => $migration->uid(),
        ];
    }

    public static function createIndexes(Migration $migration): void
    {
        $migration->createIndex(null, Table::BOT_CHECKS, ['ipHash', 'bot'], true);
        $migration->createIndex(null, Table::BOT_CHECKS, ['verdict', 'dateCreated']);
        $migration->createIndex(null, Table::BOT_PENDING, ['siteId', 'day', 'bot', 'kind', 'statusClass', 'ipHash'], true);
        $migration->createIndex(null, Table::BOT_PENDING, ['ipHash', 'bot']);
    }

    public static function addForeignKeys(Migration $migration): void
    {
        $migration->addForeignKey(null, Table::BOT_PENDING, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
    }

    public function safeUp(): bool
    {
        // Each step checked on its own: MySQL commits DDL as it goes, so a
        // failed run can leave the column without the new key.
        if (!$this->db->columnExists(Table::BOT_HITS, 'verdict')) {
            $this->addColumn(Table::BOT_HITS, 'verdict', $this->string(12)->notNull()->defaultValue('unchecked')->after('statusClass'));
        }
        // The new key first: the old one also serves the siteId foreign key,
        // and MySQL won't drop it while no other index can.
        if (Db::findIndex(Table::BOT_HITS, self::HIT_KEY, true, $this->db) === null) {
            $this->createIndex(null, Table::BOT_HITS, self::HIT_KEY, true);
        }
        $this->dropIndexIfExists(Table::BOT_HITS, ['siteId', 'day', 'bot', 'kind', 'statusClass'], true);
        if (!$this->db->tableExists(Table::BOT_CHECKS)) {
            $this->createTable(Table::BOT_CHECKS, self::checkColumns($this));
            $this->createTable(Table::BOT_PENDING, self::pendingColumns($this));
            self::createIndexes($this);
            self::addForeignKeys($this);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Table::BOT_PENDING);
        $this->dropTableIfExists(Table::BOT_CHECKS);

        return true;
    }
}
