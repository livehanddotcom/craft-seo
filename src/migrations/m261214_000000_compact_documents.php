<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use livehand\seo\db\Table;

/**
 * Documents keep one compressed copy of the document, and page views render
 * it. The head HTML and the trace are no longer stored: the head HTML is
 * the document rendered, and the trace is worked out when the control panel
 * shows it. Rows were about 11 KB, past what MySQL keeps inline, and took
 * over 20 KB each on disk; now about 1.5 KB.
 *
 * Stored rows keep their content dates (sitemap lastmod) and are re-resolved
 * in the background; until then, a page view resolves its page once.
 */
class m261214_000000_compact_documents extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->columnExists(Table::DOCUMENTS, 'headHtml')) {
            return true;
        }

        foreach (['headHtml', 'trace', 'document'] as $name) {
            if ($this->db->columnExists(Table::DOCUMENTS, $name)) {
                $this->dropColumn(Table::DOCUMENTS, $name);
            }
        }
        $this->addColumn(Table::DOCUMENTS, 'document', $this->mediumText()->after('rulesVersion'));

        // No document: every row is written again by the refresh that the
        // new rules version queues (an empty hash never matches).
        $this->update(Table::DOCUMENTS, ['hash' => '', 'rulesVersion' => null], '', [], false);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261214_000000_compact_documents cannot be reverted.\n";

        return false;
    }
}
