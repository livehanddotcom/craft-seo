<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use livehand\seo\db\Table;

/**
 * The 404 log: crawler hits, ignoring a 404, and an index for pruning.
 * "handled" was never written; a 404 that gets a redirect is removed.
 */
class m261208_000000_not_found_log extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->columnExists(Table::NOT_FOUND, 'botHits')) {
            $this->addColumn(Table::NOT_FOUND, 'botHits', $this->integer()->notNull()->defaultValue(0)->after('hitCount'));
        }
        if (!$this->db->columnExists(Table::NOT_FOUND, 'lastBot')) {
            $this->addColumn(Table::NOT_FOUND, 'lastBot', $this->string(64)->after('botHits'));
        }
        if (!$this->db->columnExists(Table::NOT_FOUND, 'ignored')) {
            $this->addColumn(Table::NOT_FOUND, 'ignored', $this->boolean()->notNull()->defaultValue(false)->after('lastSeenAt'));
        }
        if ($this->db->columnExists(Table::NOT_FOUND, 'handled')) {
            $this->dropColumn(Table::NOT_FOUND, 'handled');
        }
        $this->createIndexIfMissing(Table::NOT_FOUND, ['lastSeenAt']);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261208_000000_not_found_log cannot be reverted.\n";

        return false;
    }
}
