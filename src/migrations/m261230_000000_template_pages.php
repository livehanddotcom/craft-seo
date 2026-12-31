<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use craft\db\Table as CraftTable;
use craft\helpers\Db;
use livehand\seo\db\Table;

/**
 * Pages without an entry: templates that answer at an address of their own,
 * and the SEO values somebody gave them (see services\TemplatePages).
 * Content, not project config: editors change it on the live site.
 */
class m261230_000000_template_pages extends Migration
{
    /** @return array<string, mixed> */
    public static function columns(Migration $migration): array
    {
        return [
            'id' => $migration->primaryKey(),
            'siteId' => $migration->integer()->notNull(),
            // The address within the site, "" for its home page, and its sha1:
            // databases compare text in different ways, and an address is exact.
            'uri' => $migration->string(255)->notNull(),
            'uriHash' => $migration->char(40)->notNull(),
            // subjects\TemplatePage: found, listed or ignored.
            'state' => $migration->string(10)->notNull()->defaultValue('found'),
            // As last seen on the page: its template, its main heading, and what the
            // template says about it itself (names, separated by commas).
            'template' => $migration->string(255),
            'heading' => $migration->string(255),
            'own' => $migration->string(255),
            // Whether the last visitor to see it got "Page not found".
            'missing' => $migration->boolean()->notNull()->defaultValue(false),
            // What somebody entered: a name, and the same values as in the SEO field.
            'name' => $migration->string(255),
            'seo' => $migration->text(),
            'dateCreated' => $migration->dateTime()->notNull(),
            'dateUpdated' => $migration->dateTime()->notNull(),
            'uid' => $migration->uid(),
        ];
    }

    public static function createIndexes(Migration $migration): void
    {
        $migration->createIndexIfMissing(Table::TEMPLATE_PAGES, ['siteId', 'uriHash'], true);
        $migration->createIndexIfMissing(Table::TEMPLATE_PAGES, ['siteId', 'state']);
    }

    public static function addForeignKeys(Migration $migration): void
    {
        if (Db::findForeignKey(Table::TEMPLATE_PAGES, ['siteId'], $migration->db) === null) {
            $migration->addForeignKey(null, Table::TEMPLATE_PAGES, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        }
    }

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(Table::TEMPLATE_PAGES)) {
            $this->createTable(Table::TEMPLATE_PAGES, self::columns($this));
        }
        // Each looked for on its own: MySQL keeps what a failed run has done,
        // so the table can be there without them.
        self::createIndexes($this);
        self::addForeignKeys($this);

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Table::TEMPLATE_PAGES);

        return true;
    }
}
