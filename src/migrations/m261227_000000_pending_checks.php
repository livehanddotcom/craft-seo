<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use livehand\seo\db\Table;
use yii\db\Expression;

/** A renewed lookup may start long after this crawler was first seen. */
class m261227_000000_pending_checks extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->columnExists(Table::BOT_CHECKS, 'startedAt')) {
            $this->addColumn(Table::BOT_CHECKS, 'startedAt', $this->dateTime());
        }
        // Earlier versions didn't record the renewal time. Give the
        // oldest outstanding addresses priority for cleanup.
        $this->update(Table::BOT_CHECKS, ['startedAt' => new Expression('[[dateCreated]]')], [
            'verdict' => 'pending', 'startedAt' => null,
        ]);

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropColumn(Table::BOT_CHECKS, 'startedAt');

        return true;
    }
}
