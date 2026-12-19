<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use craft\db\Table as CraftTable;
use livehand\seo\db\Table;

/**
 * AI traffic: daily request counts per known crawler, and daily visits
 * referred by AI assistants per landing page (see services\AiTraffic).
 * Counts only; nothing about the people or machines that made them.
 */
class m261217_000000_ai_traffic extends Migration
{
    /** @return array<string, mixed> */
    public static function botColumns(Migration $migration): array
    {
        return [
            'id' => $migration->primaryKey(),
            'siteId' => $migration->integer()->notNull(),
            // The site's own calendar day (Craft's system time zone).
            'day' => $migration->date()->notNull(),
            // The crawler's robots.txt token, from the engine's registry.
            'bot' => $migration->string(64)->notNull(),
            // page, markdown, llms, robots or sitemap (engine RequestKind).
            'kind' => $migration->string(16)->notNull(),
            // The response's status code divided by 100: 2, 3, 4 or 5.
            'statusClass' => $migration->smallInteger()->notNull(),
            // verified, fake or unchecked (engine BotVerifier); added by
            // m261220_000000_verified_bots on existing installs.
            'verdict' => $migration->string(12)->notNull()->defaultValue('unchecked'),
            'hits' => $migration->integer()->notNull()->defaultValue(0),
            'lastPath' => $migration->string(255),
            'lastSeenAt' => $migration->dateTime()->notNull(),
            'dateCreated' => $migration->dateTime()->notNull(),
            'dateUpdated' => $migration->dateTime()->notNull(),
            'uid' => $migration->uid(),
        ];
    }

    /** @return array<string, mixed> */
    public static function referralColumns(Migration $migration): array
    {
        return [
            'id' => $migration->primaryKey(),
            'siteId' => $migration->integer()->notNull(),
            'day' => $migration->date()->notNull(),
            // The assistant's name (engine AiReferrer).
            'source' => $migration->string(32)->notNull(),
            'uriHash' => $migration->char(40)->notNull(),
            // The landing page's address, without its query string.
            'uri' => $migration->string(255)->notNull(),
            'hits' => $migration->integer()->notNull()->defaultValue(0),
            'lastSeenAt' => $migration->dateTime()->notNull(),
            'dateCreated' => $migration->dateTime()->notNull(),
            'dateUpdated' => $migration->dateTime()->notNull(),
            'uid' => $migration->uid(),
        ];
    }

    public static function createIndexes(Migration $migration): void
    {
        $migration->createIndex(null, Table::BOT_HITS, m261220_000000_verified_bots::HIT_KEY, true);
        $migration->createIndex(null, Table::BOT_HITS, ['day']);
        $migration->createIndex(null, Table::AI_REFERRALS, ['siteId', 'day', 'source', 'uriHash'], true);
        $migration->createIndex(null, Table::AI_REFERRALS, ['day']);
    }

    public static function addForeignKeys(Migration $migration): void
    {
        $migration->addForeignKey(null, Table::BOT_HITS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $migration->addForeignKey(null, Table::AI_REFERRALS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
    }

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(Table::BOT_HITS)) {
            // As first released: m261220_000000_verified_bots adds the verdict.
            $columns = self::botColumns($this);
            unset($columns['verdict']);
            $this->createTable(Table::BOT_HITS, $columns);
            $this->createTable(Table::AI_REFERRALS, self::referralColumns($this));
            $this->createIndex(null, Table::BOT_HITS, ['siteId', 'day', 'bot', 'kind', 'statusClass'], true);
            $this->createIndex(null, Table::BOT_HITS, ['day']);
            $this->createIndex(null, Table::AI_REFERRALS, ['siteId', 'day', 'source', 'uriHash'], true);
            $this->createIndex(null, Table::AI_REFERRALS, ['day']);
            self::addForeignKeys($this);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Table::AI_REFERRALS);
        $this->dropTableIfExists(Table::BOT_HITS);

        return true;
    }
}
