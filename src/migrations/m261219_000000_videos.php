<?php

namespace livehand\seo\migrations;

use craft\db\Migration;
use livehand\seo\db\Table;

/**
 * YouTube and Vimeo videos found in pages' content, with the details their
 * oEmbed endpoints gave (see services\Videos). One row per video, shared by
 * every page that shows it.
 */
class m261219_000000_videos extends Migration
{
    /** @return array<string, mixed> */
    public static function columns(Migration $migration): array
    {
        return [
            'id' => $migration->primaryKey(),
            // VideoLink::key(): "youtube:dQw4w9WgXcQ", "vimeo:76979871".
            'videoKey' => $migration->string(64)->notNull(),
            // The oEmbed answer's fields we use; null until a fetch succeeds.
            'details' => $migration->json(),
            // When it was last asked, and whether that failed (asked again later).
            'fetchedAt' => $migration->dateTime(),
            'failed' => $migration->boolean()->notNull()->defaultValue(false),
            'dateCreated' => $migration->dateTime()->notNull(),
            'dateUpdated' => $migration->dateTime()->notNull(),
            'uid' => $migration->uid(),
        ];
    }

    public static function createIndexes(Migration $migration): void
    {
        $migration->createIndex(null, Table::VIDEOS, ['videoKey'], true);
    }

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(Table::VIDEOS)) {
            $this->createTable(Table::VIDEOS, self::columns($this));
            self::createIndexes($this);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Table::VIDEOS);

        return true;
    }
}
