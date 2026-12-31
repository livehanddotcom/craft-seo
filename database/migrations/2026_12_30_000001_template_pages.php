<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pages without an entry: templates which answer at an address of their own, and the
 * SEO values somebody gave them. Content, not project config: editors change it on the
 * live site. Version 1.3.0 for Craft 5 has the same table, and Install uses this too.
 */
return new class extends Migration
{
    private const TABLE = 'livehandseo_template_pages';

    public function up(): void
    {
        $isNew = !Schema::hasTable(self::TABLE);
        // MySQL keeps what a try has done before it failed, so the table can be there without all of
        // its keys. They're looked for by their columns: a table from Craft 5 has other names for them.
        $hasAddresses = !$isNew && Schema::hasIndex(self::TABLE, ['siteId', 'uriHash'], 'unique');
        $hasStates = !$isNew && Schema::hasIndex(self::TABLE, ['siteId', 'state']);
        $hasSites = !$isNew && array_any(Schema::getForeignKeys(self::TABLE), static fn (array $key): bool => $key['columns'] === ['siteId']);
        $keys = static function (Blueprint $table) use ($hasAddresses, $hasStates, $hasSites): void {
            $hasAddresses || $table->unique(['siteId', 'uriHash'], self::TABLE.'_0');
            $hasStates || $table->index(['siteId', 'state'], self::TABLE.'_1');
            $hasSites || $table->foreign('siteId')->references('id')->on('sites')->onDelete('cascade')->cascadeOnUpdate();
        };
        if ($isNew) {
            Schema::create(self::TABLE, static function (Blueprint $table) use ($keys): void {
                $table->increments('id');
                $table->integer('siteId');
                // The address within the site, "" for its home page, and its sha1: databases
                // compare text in different ways, and an address is exact.
                $table->string('uri', 255);
                $table->char('uriHash', 40);
                // Publishing\TemplatePage: found, listed or ignored.
                $table->string('state', 10)->default('found');
                // As last seen on the page: its template, its main heading, and what the template
                // says about it itself (names, separated by commas).
                $table->string('template', 255)->nullable();
                $table->string('heading', 255)->nullable();
                $table->string('own', 255)->nullable();
                // Whether the last visitor to see it got "Page not found".
                $table->boolean('missing')->default(false);
                // What somebody entered: a name, and the same values as in the SEO field.
                $table->string('name', 255)->nullable();
                $table->text('seo')->nullable();
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->uuid('uid');
                $keys($table);
            });
        } else {
            Schema::table(self::TABLE, $keys);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
