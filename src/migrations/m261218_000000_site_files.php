<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use craft\db\Table as CraftTable;
use livehand\seo\db\Table;

/**
 * Site files: ads.txt, app-ads.txt, security.txt and humans.txt per site
 * (see services\SiteFiles). Content, not project config: ad ops and
 * security people update them on production, and security.txt must be
 * renewed before it expires.
 */
class m261218_000000_site_files extends Migration
{
    /** @return array<string, mixed> */
    public static function columns(Migration $migration): array
    {
        return [
            'id' => $migration->primaryKey(),
            'siteId' => $migration->integer()->notNull(),
            // The engine's SiteFile value: ads, app-ads, security or humans.
            'name' => $migration->string(16)->notNull(),
            // The text as entered; for security.txt, its fields as JSON.
            'content' => $migration->mediumText()->notNull(),
            'dateCreated' => $migration->dateTime()->notNull(),
            'dateUpdated' => $migration->dateTime()->notNull(),
            'uid' => $migration->uid(),
        ];
    }

    public static function createIndexes(Migration $migration): void
    {
        $migration->createIndex(null, Table::SITE_FILES, ['siteId', 'name'], true);
    }

    public static function addForeignKeys(Migration $migration): void
    {
        $migration->addForeignKey(null, Table::SITE_FILES, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
    }

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(Table::SITE_FILES)) {
            $this->createTable(Table::SITE_FILES, self::columns($this));
            self::createIndexes($this);
            self::addForeignKeys($this);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Table::SITE_FILES);

        return true;
    }
}
