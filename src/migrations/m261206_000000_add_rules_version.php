<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use livehand\seo\db\Table;

/**
 * Records which rules produced each stored document, so documents stored by
 * an older plugin version can be found and re-resolved after an update.
 */
class m261206_000000_add_rules_version extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->columnExists(Table::DOCUMENTS, 'rulesVersion')) {
            // Null for existing rows: they predate versioning, so they're stale.
            $this->addColumn(Table::DOCUMENTS, 'rulesVersion', $this->string(64)->after('hash'));
        }

        return true;
    }

    public function safeDown(): bool
    {
        if ($this->db->columnExists(Table::DOCUMENTS, 'rulesVersion')) {
            $this->dropColumn(Table::DOCUMENTS, 'rulesVersion');
        }

        return true;
    }
}
