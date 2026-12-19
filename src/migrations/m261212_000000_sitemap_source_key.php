<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use livehand\seo\db\Table;

/**
 * Sitemap rows get a source key: a cheap fingerprint of what the row was
 * built from. A refresh after a defaults or rules change skips rows whose
 * key matches, instead of hashing every element's content.
 */
class m261212_000000_sitemap_source_key extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->columnExists(Table::SITEMAP_ROWS, 'sourceKey')) {
            $this->addColumn(Table::SITEMAP_ROWS, 'sourceKey', $this->char(32)->after('contentHash'));
        }

        return true;
    }

    public function safeDown(): bool
    {
        if ($this->db->columnExists(Table::SITEMAP_ROWS, 'sourceKey')) {
            $this->dropColumn(Table::SITEMAP_ROWS, 'sourceKey');
        }

        return true;
    }
}
