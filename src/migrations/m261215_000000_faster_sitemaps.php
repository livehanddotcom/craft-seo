<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use craft\db\Table as CraftTable;
use livehand\seo\db\Table;

/**
 * Keeps sitemaps and llms.txt fast on large sites:
 *
 * - The group index also holds the schedule and lastmod, so counting a
 *   group and finding a file's rows read only the index, never the rows.
 * - The schedule columns get their own indexes, so finding when cached
 *   output must expire (the next scheduled post or expiry) is one lookup.
 * - Rows keep the page's title, so llms.txt can list pages by title
 *   without reading Craft's element rows, which hold all their content.
 *
 * Before, each of those read every row of the site or section: seconds
 * each with 100,000 pages.
 */
class m261215_000000_faster_sitemaps extends Migration
{
    private const GROUP = ['siteId', 'groupKey', 'elementId'];
    private const COVERING = ['siteId', 'groupKey', 'elementId', 'postDate', 'expiryDate', 'lastModified'];

    public function safeUp(): bool
    {
        // Create first: MySQL needs an index starting with siteId for the
        // site foreign key, and the new one covers it.
        $this->createIndexIfMissing(Table::SITEMAP_ROWS, self::COVERING);
        $this->dropIndexIfExists(Table::SITEMAP_ROWS, self::GROUP);
        $this->createIndexIfMissing(Table::SITEMAP_ROWS, ['siteId', 'postDate']);
        $this->createIndexIfMissing(Table::SITEMAP_ROWS, ['siteId', 'expiryDate']);

        if (!$this->db->columnExists(Table::SITEMAP_ROWS, 'title')) {
            $this->addColumn(Table::SITEMAP_ROWS, 'title', $this->string(255)->after('groupKey'));
            // Craft's titles, as the next save would store them. A correlated
            // subquery, so it runs on MySQL and PostgreSQL alike.
            $rows = $this->db->getSchema()->getRawTableName(Table::SITEMAP_ROWS);
            $this->execute(
                'UPDATE ' . $this->db->quoteTableName($rows) . ' SET [[title]] = (' .
                'SELECT [[es.title]] FROM ' . CraftTable::ELEMENTS_SITES . ' [[es]] ' .
                'WHERE [[es.elementId]] = ' . $this->db->quoteTableName($rows) . '.[[elementId]] ' .
                'AND [[es.siteId]] = ' . $this->db->quoteTableName($rows) . '.[[siteId]])'
            );
        }
        $this->createIndexIfMissing(Table::SITEMAP_ROWS, ['siteId', 'groupKey', 'title', 'elementId', 'postDate', 'expiryDate']);

        return true;
    }

    public function safeDown(): bool
    {
        $this->createIndexIfMissing(Table::SITEMAP_ROWS, self::GROUP);
        $this->dropIndexIfExists(Table::SITEMAP_ROWS, self::COVERING);
        $this->dropIndexIfExists(Table::SITEMAP_ROWS, ['siteId', 'postDate']);
        $this->dropIndexIfExists(Table::SITEMAP_ROWS, ['siteId', 'expiryDate']);
        $this->dropIndexIfExists(Table::SITEMAP_ROWS, ['siteId', 'groupKey', 'title', 'elementId', 'postDate', 'expiryDate']);
        if ($this->db->columnExists(Table::SITEMAP_ROWS, 'title')) {
            $this->dropColumn(Table::SITEMAP_ROWS, 'title');
        }

        return true;
    }
}
