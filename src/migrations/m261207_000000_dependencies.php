<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use craft\db\Table as CraftTable;
use livehand\seo\db\Table;

/**
 * Records what each stored document was built from (parent pages for its
 * breadcrumbs, its social image), so a change there refreshes it.
 */
class m261207_000000_dependencies extends Migration
{
    public function safeUp(): bool
    {
        if ($this->db->tableExists(Table::DEPENDENCIES)) {
            return true;
        }

        $this->createTable(Table::DEPENDENCIES, [
            'id' => $this->primaryKey(),
            'elementId' => $this->integer()->notNull(),
            'siteId' => $this->integer()->notNull(),
            'dependency' => $this->string(255)->notNull(),
        ]);
        $this->createIndex(null, Table::DEPENDENCIES, ['elementId', 'siteId', 'dependency'], true);
        $this->createIndex(null, Table::DEPENDENCIES, ['dependency']);
        $this->createIndex(null, Table::DEPENDENCIES, ['siteId']);
        $this->addForeignKey(null, Table::DEPENDENCIES, ['elementId'], CraftTable::ELEMENTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::DEPENDENCIES, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Table::DEPENDENCIES);

        return true;
    }
}
