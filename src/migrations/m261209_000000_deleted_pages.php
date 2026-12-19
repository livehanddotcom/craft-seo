<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use livehand\seo\db\Table;

/**
 * Deleted pages in the 404 log: which page an address belonged to, so the
 * log can name it and drop the address if the page is restored.
 */
class m261209_000000_deleted_pages extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->columnExists(Table::NOT_FOUND, 'deletedElementId')) {
            $this->addColumn(Table::NOT_FOUND, 'deletedElementId', $this->integer()->after('ignored'));
        }
        if (!$this->db->columnExists(Table::NOT_FOUND, 'deletedTitle')) {
            $this->addColumn(Table::NOT_FOUND, 'deletedTitle', $this->string(255)->after('deletedElementId'));
        }
        $this->createIndexIfMissing(Table::NOT_FOUND, ['deletedElementId']);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261209_000000_deleted_pages cannot be reverted.\n";

        return false;
    }
}
