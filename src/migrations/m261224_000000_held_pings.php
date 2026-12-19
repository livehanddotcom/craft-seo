<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Queue;
use DateTime;
use livehand\seo\jobs\RefreshScheduled;
use livehand\seo\db\Table;

/**
 * IndexNow pings held before the schedule table (m261223) were in the
 * cache, and are lost with the update: holds them again for pages still
 * waiting for their post date, refreshed (and pinged) when they go live.
 */
class m261224_000000_held_pings extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->tableExists(Table::SCHEDULE) || !$this->db->tableExists(Table::SITEMAP_ROWS)) {
            return true;
        }
        $slots = [];
        $future = (new Query())
            ->select(['elementId', 'siteId', 'postDate'])
            ->from(Table::SITEMAP_ROWS)
            ->where(['>', 'postDate', gmdate('Y-m-d H:i:s')]);
        foreach ($future->batch(500) as $rows) {
            foreach ($rows as $row) {
                // Refreshed when it goes live, as Schedule::refreshAt() would.
                $slot = (int)(ceil((strtotime($row['postDate'] . ' UTC') + 60) / 60) * 60);
                $slotDb = Db::prepareDateForDb(new DateTime('@' . $slot));
                $where = ['elementId' => (int)$row['elementId'], 'siteId' => (int)$row['siteId']];
                Db::upsert(Table::SCHEDULE, $where + ['pingHeld' => true, 'refreshAt' => $slotDb], ['pingHeld' => true]);
                // An earlier refresh already scheduled (a sale) stays first.
                Db::update(Table::SCHEDULE, ['refreshAt' => $slotDb], ['and', $where, ['or', ['refreshAt' => null], ['>', 'refreshAt', $slotDb]]]);
                $slots[$slot] = true;
            }
        }
        foreach (array_keys($slots) as $slot) {
            Queue::push(new RefreshScheduled(), null, max(0, $slot - time()));
        }

        return true;
    }

    public function safeDown(): bool
    {
        return true;
    }
}
