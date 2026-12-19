<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use livehand\seo\db\Table;

/**
 * Sitemap rows get what serving needs: a content hash (so lastmod moves
 * only when content changes, not on resaves), the entry's schedule (so
 * scheduled and expired entries are filtered when the sitemap is served),
 * and an index that pages through a group in element order.
 */
class m261206_000001_sitemap_row_details extends Migration
{
    public function safeUp(): bool
    {
        $columns = [
            'contentHash' => $this->char(64),
            'postDate' => $this->dateTime(),
            'expiryDate' => $this->dateTime(),
        ];
        foreach ($columns as $name => $type) {
            if (!$this->db->columnExists(Table::SITEMAP_ROWS, $name)) {
                $this->addColumn(Table::SITEMAP_ROWS, $name, $type);
            }
        }

        // Create first: MySQL needs an index starting with siteId for the
        // site foreign key, and the new one covers it.
        $this->createIndexIfMissing(Table::SITEMAP_ROWS, ['siteId', 'groupKey', 'elementId']);
        $this->dropIndexIfExists(Table::SITEMAP_ROWS, ['siteId', 'groupKey']);

        return true;
    }

    public function safeDown(): bool
    {
        $this->createIndexIfMissing(Table::SITEMAP_ROWS, ['siteId', 'groupKey']);
        $this->dropIndexIfExists(Table::SITEMAP_ROWS, ['siteId', 'groupKey', 'elementId']);
        foreach (['contentHash', 'postDate', 'expiryDate'] as $name) {
            if ($this->db->columnExists(Table::SITEMAP_ROWS, $name)) {
                $this->dropColumn(Table::SITEMAP_ROWS, $name);
            }
        }

        return true;
    }
}
