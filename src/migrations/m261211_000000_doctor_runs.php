<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use livehand\seo\db\Table;

/**
 * The Doctor: reports of the live site as fetched over HTTP.
 */
class m261211_000000_doctor_runs extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->tableExists(Table::DOCTOR_RUNS)) {
            $this->createTable(Table::DOCTOR_RUNS, [
                'id' => $this->primaryKey(),
                'startedFrom' => $this->string(20)->notNull(),
                'report' => $this->mediumText()->notNull(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, Table::DOCTOR_RUNS, ['dateCreated']);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Table::DOCTOR_RUNS);

        return true;
    }
}
