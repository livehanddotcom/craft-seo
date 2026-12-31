<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use craft\db\Table as CraftTable;
use livehand\seo\db\Table;

class Install extends Migration
{
    public function safeUp(): bool
    {
        $this->createTables();
        $this->createIndexes();
        $this->addForeignKeys();

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Table::TEMPLATE_PAGES);
        $this->dropTableIfExists(Table::STATE);
        $this->dropTableIfExists(Table::NOT_FOUND_DAILY);
        $this->dropTableIfExists(Table::SCHEDULE);
        $this->dropTableIfExists(Table::VIDEOS);
        $this->dropTableIfExists(Table::SITE_FILES);
        $this->dropTableIfExists(Table::BOT_PENDING);
        $this->dropTableIfExists(Table::BOT_CHECKS);
        $this->dropTableIfExists(Table::AI_REFERRALS);
        $this->dropTableIfExists(Table::BOT_HITS);
        $this->dropTableIfExists(Table::INDEXNOW_LOG);
        $this->dropTableIfExists(Table::DOCTOR_RUNS);
        $this->dropTableIfExists(Table::FINDINGS);
        $this->dropTableIfExists(Table::NOT_FOUND);
        $this->dropTableIfExists(Table::REDIRECTS);
        $this->dropTableIfExists(Table::DEPENDENCIES);
        $this->dropTableIfExists(Table::SITEMAP_ROWS);
        $this->dropTableIfExists(Table::DOCUMENTS);

        return true;
    }

    private function createTables(): void
    {
        $this->createTable(Table::DOCUMENTS, [
            'id' => $this->primaryKey(),
            'elementId' => $this->integer()->notNull(),
            'siteId' => $this->integer()->notNull(),
            'hash' => $this->char(64)->notNull(),
            // The page's own content (title, slug, URI, field values) and when it last changed:
            // JSON-LD dateModified and sitemap lastmod use it, so resaves without changes move neither.
            'contentHash' => $this->char(64),
            'contentChangedAt' => $this->dateTime(),
            // Rules revision and settings fingerprint that produced the row (see Documents::rulesVersion()).
            'rulesVersion' => $this->string(64),
            // The resolved document, compressed (see Documents::packDocument()). Page views render it.
            'document' => $this->mediumText(),
            // For SEO checks: indexed as itself, and keys for duplicate titles and descriptions.
            'indexable' => $this->boolean(),
            'titleKey' => $this->char(40),
            'descriptionKey' => $this->char(40),
            'computedAt' => $this->dateTime()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createTable(Table::SITEMAP_ROWS, [
            'id' => $this->primaryKey(),
            'elementId' => $this->integer()->notNull(),
            'siteId' => $this->integer()->notNull(),
            // Which sitemap file group the row belongs to (e.g. a section handle).
            'groupKey' => $this->string(255)->notNull(),
            // The page's title, for llms.txt's lists (ordered and labelled by it).
            'title' => $this->string(255),
            'row' => $this->json(),
            // Moves only when contentHash changes, so resaves don't touch lastmod.
            'lastModified' => $this->dateTime(),
            'contentHash' => $this->char(64),
            // The entry's schedule, filtered when the sitemap is served.
            'postDate' => $this->dateTime(),
            'expiryDate' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createTable(Table::DEPENDENCIES, [
            'id' => $this->primaryKey(),
            'elementId' => $this->integer()->notNull(),
            'siteId' => $this->integer()->notNull(),
            // "element:{id}" or "uri:{siteId}:{uri}"; see services\Dependencies.
            'dependency' => $this->string(255)->notNull(),
        ]);

        $this->createTable(Table::REDIRECTS, [
            'id' => $this->primaryKey(),
            'siteId' => $this->integer(), // null = all sites
            // sha1 of the normalized source, so exact matches are one indexed lookup however long the URI is.
            'sourceHash' => $this->char(40)->notNull(),
            'source' => $this->text()->notNull(),
            'destination' => $this->text(), // null only for 410 Gone
            'statusCode' => $this->smallInteger()->notNull()->defaultValue(301),
            'matchType' => $this->string(10)->notNull()->defaultValue('exact'),
            'priority' => $this->integer()->notNull()->defaultValue(0),
            'elementId' => $this->integer(), // set for redirects created automatically on slug/URI change
            'enabled' => $this->boolean()->notNull()->defaultValue(true),
            'hitCount' => $this->integer()->notNull()->defaultValue(0),
            'lastHitAt' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createTable(Table::NOT_FOUND, [
            'id' => $this->primaryKey(),
            'siteId' => $this->integer()->notNull(),
            'uriHash' => $this->char(40)->notNull(),
            'uri' => $this->text()->notNull(),
            'lastReferrer' => $this->text(),
            'hitCount' => $this->integer()->notNull()->defaultValue(1),
            'botHits' => $this->integer()->notNull()->defaultValue(0), // of hitCount, by self-declared crawlers
            'lastBot' => $this->string(64), // the last crawler's robots.txt token
            'firstSeenAt' => $this->dateTime()->notNull(),
            'lastSeenAt' => $this->dateTime()->notNull(),
            'ignored' => $this->boolean()->notNull()->defaultValue(false),
            // Set when the address belonged to a page that was deleted (added before anyone asks for it).
            'deletedElementId' => $this->integer(),
            'deletedTitle' => $this->string(255),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createTable(Table::FINDINGS, [
            'id' => $this->primaryKey(),
            'siteId' => $this->integer()->notNull(),
            'elementId' => $this->integer(), // null for section- and site-scoped findings
            'checkId' => $this->string(100)->notNull(),
            'severity' => $this->string(20)->notNull(),
            'evidence' => $this->string(20)->notNull(),
            'effort' => $this->string(20)->notNull(),
            'payload' => $this->json(),
            'detectedAt' => $this->dateTime()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createTable(Table::DOCTOR_RUNS, [
            'id' => $this->primaryKey(),
            'startedFrom' => $this->string(20)->notNull(), // "cp" or "console"
            'report' => $this->mediumText()->notNull(), // JSON; see Doctor::run()
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createTable(Table::INDEXNOW_LOG, m261216_000000_indexnow_log::columns($this));
        $this->createTable(Table::BOT_HITS, m261217_000000_ai_traffic::botColumns($this));
        $this->createTable(Table::AI_REFERRALS, m261217_000000_ai_traffic::referralColumns($this));
        $this->createTable(Table::SITE_FILES, m261218_000000_site_files::columns($this));
        $this->createTable(Table::VIDEOS, m261219_000000_videos::columns($this));
        $this->createTable(Table::BOT_CHECKS, m261220_000000_verified_bots::checkColumns($this) + ['startedAt' => $this->dateTime()]);
        $this->createTable(Table::BOT_PENDING, m261220_000000_verified_bots::pendingColumns($this));
        $this->createTable(Table::SCHEDULE, m261223_000000_schedule::columns($this));
        $this->createTable(Table::NOT_FOUND_DAILY, m261225_000000_not_found_daily::columns($this));
        $this->createTable(Table::STATE, m261226_000000_state::columns($this));
        $this->createTable(Table::TEMPLATE_PAGES, m261230_000000_template_pages::columns($this));
    }

    private function createIndexes(): void
    {
        // The page-view lookup. Must stay a single unique-index hit.
        $this->createIndex(null, Table::DOCUMENTS, ['elementId', 'siteId'], true);
        // Duplicate titles and descriptions compare indexable pages per site.
        $this->createIndex(null, Table::DOCUMENTS, ['siteId', 'indexable', 'titleKey']);
        $this->createIndex(null, Table::DOCUMENTS, ['siteId', 'indexable', 'descriptionKey']);

        $this->createIndex(null, Table::SITEMAP_ROWS, ['elementId', 'siteId'], true);
        // Counting a group and paging through it read only this index (see Sitemaps).
        $this->createIndex(null, Table::SITEMAP_ROWS, ['siteId', 'groupKey', 'elementId', 'postDate', 'expiryDate', 'lastModified']);
        // When cached sitemaps expire: the next scheduled post or expiry.
        $this->createIndex(null, Table::SITEMAP_ROWS, ['siteId', 'postDate']);
        $this->createIndex(null, Table::SITEMAP_ROWS, ['siteId', 'expiryDate']);
        // llms.txt lists ordered by title.
        $this->createIndex(null, Table::SITEMAP_ROWS, ['siteId', 'groupKey', 'title', 'elementId', 'postDate', 'expiryDate']);

        $this->createIndex(null, Table::DEPENDENCIES, ['elementId', 'siteId', 'dependency'], true);
        $this->createIndex(null, Table::DEPENDENCIES, ['dependency']);
        $this->createIndex(null, Table::DEPENDENCIES, ['siteId']);

        $this->createIndex(null, Table::REDIRECTS, ['sourceHash', 'siteId']);
        $this->createIndex(null, Table::REDIRECTS, ['matchType', 'enabled']);
        $this->createIndex(null, Table::REDIRECTS, ['elementId']);

        $this->createIndex(null, Table::NOT_FOUND, ['siteId', 'uriHash'], true);
        $this->createIndex(null, Table::NOT_FOUND, ['lastSeenAt']);
        $this->createIndex(null, Table::NOT_FOUND, ['deletedElementId']);

        $this->createIndex(null, Table::FINDINGS, ['siteId', 'checkId']);
        $this->createIndex(null, Table::FINDINGS, ['elementId', 'siteId']);
        // One row per check per page (see m261222_000000_unique_findings).
        $this->createIndex(null, Table::FINDINGS, ['elementId', 'siteId', 'checkId'], true);
        // A check's pages, listed by site and element.
        $this->createIndex(null, Table::FINDINGS, ['checkId', 'siteId', 'elementId']);
        $this->createIndex(null, Table::DOCTOR_RUNS, ['dateCreated']);
        $this->createIndex(null, Table::INDEXNOW_LOG, ['dateCreated']);
        m261217_000000_ai_traffic::createIndexes($this);
        m261218_000000_site_files::createIndexes($this);
        m261219_000000_videos::createIndexes($this);
        m261220_000000_verified_bots::createIndexes($this);
        m261223_000000_schedule::createIndexes($this);
        m261225_000000_not_found_daily::createIndexes($this);
        m261226_000000_state::createIndexes($this);
        m261230_000000_template_pages::createIndexes($this);
    }

    private function addForeignKeys(): void
    {
        $this->addForeignKey(null, Table::DOCUMENTS, ['elementId'], CraftTable::ELEMENTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::DOCUMENTS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');

        $this->addForeignKey(null, Table::SITEMAP_ROWS, ['elementId'], CraftTable::ELEMENTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::SITEMAP_ROWS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');

        $this->addForeignKey(null, Table::DEPENDENCIES, ['elementId'], CraftTable::ELEMENTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::DEPENDENCIES, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');

        $this->addForeignKey(null, Table::REDIRECTS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::REDIRECTS, ['elementId'], CraftTable::ELEMENTS, ['id'], 'SET NULL');

        $this->addForeignKey(null, Table::NOT_FOUND, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');

        $this->addForeignKey(null, Table::FINDINGS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, Table::FINDINGS, ['elementId'], CraftTable::ELEMENTS, ['id'], 'CASCADE');

        m261217_000000_ai_traffic::addForeignKeys($this);
        m261218_000000_site_files::addForeignKeys($this);
        m261220_000000_verified_bots::addForeignKeys($this);
        m261223_000000_schedule::addForeignKeys($this);
        m261225_000000_not_found_daily::addForeignKeys($this);
        m261230_000000_template_pages::addForeignKeys($this);
    }
}
