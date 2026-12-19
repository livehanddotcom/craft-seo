<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use livehand\seo\db\Table;

/**
 * Documents remember when their page's content last changed (and a hash
 * of that content), so JSON-LD dateModified and sitemap lastmod move only
 * when the content does, not on every resave. The content hash also lets
 * refreshes skip hashing unchanged pages, which replaces the sitemap
 * rows' source key.
 */
class m261213_000000_document_content_state extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->columnExists(Table::DOCUMENTS, 'contentHash')) {
            $this->addColumn(Table::DOCUMENTS, 'contentHash', $this->char(64)->after('hash'));
        }
        if (!$this->db->columnExists(Table::DOCUMENTS, 'contentChangedAt')) {
            $this->addColumn(Table::DOCUMENTS, 'contentChangedAt', $this->dateTime()->after('contentHash'));
        }
        if ($this->db->columnExists(Table::SITEMAP_ROWS, 'sourceKey')) {
            $this->dropColumn(Table::SITEMAP_ROWS, 'sourceKey');
        }

        return true;
    }

    public function safeDown(): bool
    {
        foreach (['contentHash', 'contentChangedAt'] as $name) {
            if ($this->db->columnExists(Table::DOCUMENTS, $name)) {
                $this->dropColumn(Table::DOCUMENTS, $name);
            }
        }

        return true;
    }
}
