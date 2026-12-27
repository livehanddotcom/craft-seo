<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LiveHand\Seo\Engine\Sitemap\SitemapRow;
use LiveHand\Seo\Engine\Sitemap\SitemapXml;

/**
 * One row per page instead of five tables. Install uses this too, so it checks
 * each table instead of expecting a particular version.
 */
return new class extends Migration
{
    public function up(): void
    {
        $isUpgrade = Schema::hasTable('livehandseo_documents');
        if ($isUpgrade) {
            // MySQL can't undo an earlier try which stopped halfway, so start over. Craft 5
            // keeps dependencies differently, and the check records them again.
            $this->down();
        }
        if (!Schema::hasTable('livehandseo_pages')) {
            $this->createPages();
        }
        if (!Schema::hasTable('livehandseo_changes')) {
            // No index on availableAt. The table is nearly always empty, and every save writes to it.
            Schema::create('livehandseo_changes', static function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->integer('elementId');
                $table->boolean('expand')->default(true);
                $table->smallInteger('attempts')->default(0);
                $table->dateTime('availableAt');
                $table->dateTime('dateCreated');
            });
        }
        if (!Schema::hasTable('livehandseo_purges')) {
            // Also nearly always empty.
            Schema::create('livehandseo_purges', static function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->integer('elementId');
                $table->integer('siteId');
                $table->dateTime('dateCreated');
            });
        }
        if (!Schema::hasTable('livehandseo_dependencies')) {
            Schema::create('livehandseo_dependencies', static function (Blueprint $table): void {
                $table->string('dependency', 100);
                $table->integer('elementId');
                $table->integer('siteId');
                $table->primary(['dependency', 'elementId', 'siteId']);
                $table->index(['elementId', 'siteId'], 'livehandseo_dependencies_page');
                $table->index(['siteId'], 'livehandseo_dependencies_site');
                $table->foreign('elementId', 'livehandseo_dependencies_element_fk')->references('id')->on('elements')->cascadeOnDelete();
                $table->foreign('siteId', 'livehandseo_dependencies_site_fk')->references('id')->on('sites')->cascadeOnDelete()->cascadeOnUpdate();
            });
        }
        // Craft 5 cleared the ID when a page was removed for good. Its old addresses then
        // looked like redirects somebody made, to an address where nothing is.
        foreach (Schema::getForeignKeys('livehandseo_redirects') as $key) {
            if ($key['columns'] === ['elementId']) {
                Schema::table('livehandseo_redirects', static fn (Blueprint $table) => $table->dropForeign($key['name']));
            }
        }
        // Version 1.0.2 and later can still tell them apart. No element has this ID.
        DB::table('livehandseo_redirects')->whereNull('elementId')->where(['matchType' => 'exact', 'priority' => -1])->update(['elementId' => 0]);
        if ($isUpgrade) {
            $this->copyPages();
            // Craft 5 checked other elements too, and nothing would ever remove their issues.
            DB::table('livehandseo_findings')->whereNotIn('elementId', DB::table('entries')->select('id'))->delete();
        }
        // Drop documents first. As long as it exists, the pages aren't complete.
        foreach (['documents', 'alternates', 'sitemap_rows', 'schedule'] as $name) {
            Schema::dropIfExists("livehandseo_$name");
        }
        // Without this row the check is due, and goes through every page.
        DB::table('livehandseo_state')->where('name', 'check')->delete();
    }

    private function createPages(): void
    {
        Schema::create('livehandseo_pages', static function (Blueprint $table): void {
            $table->integer('elementId');
            $table->integer('siteId');
            // The entry's dateUpdated when this was rendered. Views only use a page made from the entry as it is now.
            $table->dateTime('source')->nullable();
            $table->text('url');
            $table->string('slug')->nullable();
            $table->boolean('indexable')->default(false);
            $table->boolean('listed')->default(false);
            $table->dateTime('lastModified')->nullable();
            $table->char('contentHash', 64)->nullable();
            $table->char('titleKey', 40)->nullable();
            $table->char('descriptionKey', 40)->nullable();
            // The rules the text was made with.
            $table->char('policy', 64)->nullable();
            // Hashes of what visitors get, and of everything else about the page.
            $table->char('served', 32)->nullable();
            $table->char('rest', 32)->nullable();
            // Replaced by every write, so a slower process can tell that its page is out of date.
            $table->bigInteger('token');
            $table->mediumText('sitemap')->nullable();
            $table->mediumText('head')->nullable();
            $table->mediumText('document')->nullable();
            $table->mediumText('text')->nullable();
            $table->primary(['elementId', 'siteId']);
            $table->index(['siteId', 'listed', 'elementId', 'lastModified'], 'livehandseo_pages_listed');
            // Craft has no index with the slugs of one site in order.
            $table->index(['siteId', 'slug'], 'livehandseo_pages_slug');
            $table->index(['siteId', 'indexable', 'titleKey'], 'livehandseo_pages_title');
            $table->index(['siteId', 'indexable', 'descriptionKey'], 'livehandseo_pages_description');
            // No key on elementId. A page outlives its deleted entry until search engines have been told.
            $table->foreign('siteId', 'livehandseo_pages_site_fk')->references('id')->on('sites')->cascadeOnDelete()->cascadeOnUpdate();
        });
    }

    /**
     * Keep the sitemaps complete, and each page's content date, until the check
     * has rendered the page. Without a source, no view uses these rows.
     */
    private function copyPages(): void
    {
        $xml = Schema::hasTable('livehandseo_sitemap_rows');
        $utc = new DateTimeZone('UTC');
        DB::table('livehandseo_documents as d')
            // Craft 5 stored other elements too, such as categories, and also pages which aren't
            // published yet. The check would tell search engines that those are gone.
            ->join('entries as n', 'n.id', '=', 'd.elementId')->where('n.postDate', '<=', now()->utc())
            ->when($xml, static fn ($query) => $query->leftJoin('livehandseo_sitemap_rows as r', static fn ($join) => $join
                ->on('r.elementId', '=', 'd.elementId')->on('r.siteId', '=', 'd.siteId'))
                ->addSelect(['r.row', 'r.lastModified']))
            ->addSelect(['d.id', 'd.elementId', 'd.siteId', 'd.contentHash', 'd.contentChangedAt', 'd.indexable', 'd.titleKey', 'd.descriptionKey'])
            ->chunkById(500, static function ($rows) use ($utc): void {
                $pages = [];
                foreach ($rows as $row) {
                    $url = isset($row->row) ? SitemapRow::fromArray((array)json_decode($row->row, true)) : null;
                    if ($url && $row->lastModified) {
                        $url = $url->withLastModified(new DateTimeImmutable($row->lastModified, $utc));
                    }
                    $pages[] = [
                        'elementId' => $row->elementId, 'siteId' => $row->siteId, 'url' => $url->loc ?? '',
                        'indexable' => (bool)$row->indexable, 'listed' => $url !== null,
                        'lastModified' => $row->contentChangedAt ?? $row->lastModified ?? null, 'contentHash' => $row->contentHash,
                        'titleKey' => $row->titleKey, 'descriptionKey' => $row->descriptionKey,
                        'sitemap' => $url ? SitemapXml::url($url) : null, 'token' => random_int(1, PHP_INT_MAX),
                    ];
                }
                DB::table('livehandseo_pages')->insert($pages);
            }, 'd.id', 'id');
    }

    public function down(): void
    {
        foreach (['purges', 'changes', 'dependencies', 'pages'] as $name) {
            Schema::dropIfExists("livehandseo_$name");
        }
    }
};
