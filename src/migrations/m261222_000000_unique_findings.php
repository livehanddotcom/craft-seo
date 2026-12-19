<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use craft\db\Query;
use craft\helpers\Db;
use livehand\seo\db\Table;

/**
 * One row per check per page: two requests storing the same page at once
 * could each write its findings, and the issue was counted twice. Removes
 * such duplicates, keeping the first, then makes it a unique key.
 */
class m261222_000000_unique_findings extends Migration
{
    public function safeUp(): bool
    {
        $duplicates = (new Query())
            ->select(['elementId', 'siteId', 'checkId', 'keep' => 'MIN([[id]])'])
            ->from(Table::FINDINGS)
            ->where(['not', ['elementId' => null]])
            ->groupBy(['elementId', 'siteId', 'checkId'])
            ->having('COUNT(*) > 1')
            ->all($this->db);
        foreach ($duplicates as $row) {
            Db::delete(Table::FINDINGS, ['and',
                ['elementId' => $row['elementId'], 'siteId' => $row['siteId'], 'checkId' => $row['checkId']],
                ['not', ['id' => $row['keep']]],
            ], [], $this->db);
        }
        if (!Db::findIndex(Table::FINDINGS, ['elementId', 'siteId', 'checkId'], true, $this->db)) {
            $this->createIndex(null, Table::FINDINGS, ['elementId', 'siteId', 'checkId'], true);
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261222_000000_unique_findings cannot be reverted.\n";

        return false;
    }
}
