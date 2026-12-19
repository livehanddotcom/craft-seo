<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use livehand\seo\db\Table;

/**
 * Indexes for the queries SEO issues runs on big sites: duplicate titles
 * and descriptions (indexable pages only, per site) and a check's pages,
 * listed by site and element.
 */
class m261221_000000_query_indexes extends Migration
{
    public function safeUp(): bool
    {
        // New first: MySQL keeps an index a foreign key (siteId) needs until another covers it.
        $this->createIndexIfMissing(Table::DOCUMENTS, ['siteId', 'indexable', 'titleKey']);
        $this->createIndexIfMissing(Table::DOCUMENTS, ['siteId', 'indexable', 'descriptionKey']);
        $this->createIndexIfMissing(Table::FINDINGS, ['checkId', 'siteId', 'elementId']);
        $this->dropIndexIfExists(Table::DOCUMENTS, ['siteId', 'titleKey']);
        $this->dropIndexIfExists(Table::DOCUMENTS, ['siteId', 'descriptionKey']);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261221_000000_query_indexes cannot be reverted.\n";

        return false;
    }
}
