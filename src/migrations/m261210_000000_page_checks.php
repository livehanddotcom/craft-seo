<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use livehand\seo\db\Table;

/**
 * SEO checks: each stored page records whether search engines index it as
 * itself, and keys for its title and description, so duplicates across a
 * site are one indexed GROUP BY. Findings are looked up by page.
 */
class m261210_000000_page_checks extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->columnExists(Table::DOCUMENTS, 'indexable')) {
            $this->addColumn(Table::DOCUMENTS, 'indexable', $this->boolean()->after('trace'));
        }
        if (!$this->db->columnExists(Table::DOCUMENTS, 'titleKey')) {
            $this->addColumn(Table::DOCUMENTS, 'titleKey', $this->char(40)->after('indexable'));
        }
        if (!$this->db->columnExists(Table::DOCUMENTS, 'descriptionKey')) {
            $this->addColumn(Table::DOCUMENTS, 'descriptionKey', $this->char(40)->after('titleKey'));
        }
        $this->createIndexIfMissing(Table::DOCUMENTS, ['siteId', 'titleKey']);
        $this->createIndexIfMissing(Table::DOCUMENTS, ['siteId', 'descriptionKey']);
        $this->createIndexIfMissing(Table::FINDINGS, ['elementId', 'siteId']);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261210_000000_page_checks cannot be reverted.\n";

        return false;
    }
}
