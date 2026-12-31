<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Migrations which also set up a new site. Each checks what is there already. */
    private const PARTS = [
        __DIR__.'/2026_12_22_000001_pages.php',
        __DIR__.'/2026_12_30_000001_template_pages.php',
    ];
    private const TABLES = [
        'livehandseo_redirects',
        'livehandseo_404s',
        'livehandseo_404s_daily',
        'livehandseo_findings',
        'livehandseo_doctor_runs',
        'livehandseo_indexnow',
        'livehandseo_bot_hits',
        'livehandseo_bot_checks',
        'livehandseo_bot_pending',
        'livehandseo_ai_referrals',
        'livehandseo_site_files',
        'livehandseo_videos',
        'livehandseo_state',
    ];

    public function up(): void
    {
        $missing = array_filter(self::TABLES, static fn (string $table) => !Schema::hasTable($table));
        if (count($missing) < count(self::TABLES)) {
            $isEmpty = !Schema::hasTable('livehandseo_documents') && array_all(array_diff(self::TABLES, $missing),
                static fn (string $table) => !DB::table($table)->exists());
            if (!$isEmpty && $missing) {
                throw new RuntimeException('Incomplete LiveHand SEO schema. Missing '.implode(', ', $missing));
            }
            if (!$isEmpty) {
                // The site has the full schema already, after restoring a backup.
                $this->parts();
                return;
            }
            // MySQL can't undo an earlier try which stopped halfway.
            $this->down();
        }

        Schema::create('livehandseo_redirects', static function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('siteId')->nullable();
            $table->char('sourceHash', 40);
            $table->text('source');
            $table->text('destination')->nullable();
            $table->smallInteger('statusCode')->default(301);
            $table->string('matchType', 10)->default('exact');
            $table->integer('priority')->default(0);
            $table->integer('elementId')->nullable();
            $table->boolean('enabled')->default(true);
            $table->integer('hitCount')->default(0);
            $table->dateTime('lastHitAt')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->uuid('uid');
            $table->index(['sourceHash', 'siteId'], 'livehandseo_redirects_0');
            $table->index(['matchType', 'enabled'], 'livehandseo_redirects_1');
            $table->index(['elementId'], 'livehandseo_redirects_2');
            $table->foreign('siteId')->references('id')->on('sites')->onDelete('cascade')->cascadeOnUpdate();
            // No key on elementId. The old addresses of a page still belong to it after it's removed for good.
        });

        Schema::create('livehandseo_404s', static function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('siteId');
            $table->char('uriHash', 40);
            $table->text('uri');
            $table->text('lastReferrer')->nullable();
            $table->integer('hitCount')->default(1);
            $table->integer('botHits')->default(0);
            $table->string('lastBot', 64)->nullable();
            $table->dateTime('firstSeenAt');
            $table->dateTime('lastSeenAt');
            $table->boolean('ignored')->default(false);
            $table->integer('deletedElementId')->nullable();
            $table->string('deletedTitle', 255)->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->uuid('uid');
            $table->unique(['siteId', 'uriHash'], 'livehandseo_404s_0');
            $table->index(['lastSeenAt'], 'livehandseo_404s_1');
            $table->index(['deletedElementId'], 'livehandseo_404s_2');
            $table->foreign('siteId')->references('id')->on('sites')->onDelete('cascade')->cascadeOnUpdate();
        });

        Schema::create('livehandseo_404s_daily', static function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('siteId');
            $table->date('day');
            $table->integer('hits')->default(0);
            $table->integer('botHits')->default(0);
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->uuid('uid');
            $table->unique(['siteId', 'day'], 'livehandseo_404s_daily_0');
            $table->index(['day'], 'livehandseo_404s_daily_1');
            $table->foreign('siteId')->references('id')->on('sites')->onDelete('cascade')->cascadeOnUpdate();
        });

        Schema::create('livehandseo_findings', static function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('siteId');
            $table->integer('elementId')->nullable();
            $table->string('checkId', 100);
            $table->string('severity', 20);
            $table->string('evidence', 20);
            $table->string('effort', 20);
            $table->json('payload')->nullable();
            $table->dateTime('detectedAt');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->uuid('uid');
            $table->index(['siteId', 'checkId'], 'livehandseo_findings_0');
            $table->index(['elementId', 'siteId'], 'livehandseo_findings_1');
            $table->unique(['elementId', 'siteId', 'checkId'], 'livehandseo_findings_2');
            $table->index(['checkId', 'siteId', 'elementId'], 'livehandseo_findings_3');
            $table->foreign('siteId')->references('id')->on('sites')->onDelete('cascade')->cascadeOnUpdate();
            $table->foreign('elementId')->references('id')->on('elements')->onDelete('cascade');
        });

        Schema::create('livehandseo_doctor_runs', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('startedFrom', 20);
            $table->mediumText('report');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->uuid('uid');
            $table->index(['dateCreated'], 'livehandseo_doctor_runs_0');
        });

        Schema::create('livehandseo_indexnow', static function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('siteId')->nullable();
            $table->integer('urlCount');
            $table->string('firstUrl', 255)->nullable();
            $table->smallInteger('statusCode')->nullable();
            $table->boolean('ok')->default(false);
            $table->string('message', 255);
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->uuid('uid');
            $table->index(['dateCreated'], 'livehandseo_indexnow_0');
        });

        Schema::create('livehandseo_bot_hits', static function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('siteId');
            $table->date('day');
            $table->string('bot', 64);
            $table->string('kind', 16);
            $table->smallInteger('statusClass');
            $table->string('verdict', 12)->default('unchecked');
            $table->integer('hits')->default(0);
            $table->string('lastPath', 255)->nullable();
            $table->dateTime('lastSeenAt');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->uuid('uid');
            $table->unique(['siteId', 'day', 'bot', 'kind', 'statusClass', 'verdict'], 'livehandseo_bot_hits_0');
            $table->index(['day'], 'livehandseo_bot_hits_1');
            $table->foreign('siteId')->references('id')->on('sites')->onDelete('cascade')->cascadeOnUpdate();
        });

        Schema::create('livehandseo_bot_checks', static function (Blueprint $table): void {
            $table->increments('id');
            $table->char('ipHash', 64);
            $table->string('bot', 64);
            $table->string('ip', 45)->nullable();
            $table->string('verdict', 12);
            $table->smallInteger('tries')->default(0);
            $table->dateTime('checkedAt')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->uuid('uid');
            $table->dateTime('startedAt')->nullable();
            $table->unique(['ipHash', 'bot'], 'livehandseo_bot_checks_0');
            $table->index(['verdict', 'dateCreated'], 'livehandseo_bot_checks_1');
        });

        Schema::create('livehandseo_bot_pending', static function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('siteId');
            $table->date('day');
            $table->string('bot', 64);
            $table->string('kind', 16);
            $table->smallInteger('statusClass');
            $table->char('ipHash', 64);
            $table->integer('hits')->default(0);
            $table->string('lastPath', 255)->nullable();
            $table->dateTime('lastSeenAt');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->uuid('uid');
            $table->unique(['siteId', 'day', 'bot', 'kind', 'statusClass', 'ipHash'], 'livehandseo_bot_pending_0');
            $table->index(['ipHash', 'bot'], 'livehandseo_bot_pending_1');
            $table->foreign('siteId')->references('id')->on('sites')->onDelete('cascade')->cascadeOnUpdate();
        });

        Schema::create('livehandseo_ai_referrals', static function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('siteId');
            $table->date('day');
            $table->string('source', 32);
            $table->char('uriHash', 40);
            $table->string('uri', 255);
            $table->integer('hits')->default(0);
            $table->dateTime('lastSeenAt');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->uuid('uid');
            $table->unique(['siteId', 'day', 'source', 'uriHash'], 'livehandseo_ai_referrals_0');
            $table->index(['day'], 'livehandseo_ai_referrals_1');
            $table->foreign('siteId')->references('id')->on('sites')->onDelete('cascade')->cascadeOnUpdate();
        });

        Schema::create('livehandseo_site_files', static function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('siteId');
            $table->string('name', 16);
            $table->mediumText('content');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->uuid('uid');
            $table->unique(['siteId', 'name'], 'livehandseo_site_files_0');
            $table->foreign('siteId')->references('id')->on('sites')->onDelete('cascade')->cascadeOnUpdate();
        });

        Schema::create('livehandseo_videos', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('videoKey', 64);
            $table->json('details')->nullable();
            $table->dateTime('fetchedAt')->nullable();
            $table->boolean('failed')->default(false);
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->uuid('uid');
            $table->unique(['videoKey'], 'livehandseo_videos_0');
        });

        Schema::create('livehandseo_state', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name', 50);
            $table->mediumText('value');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->uuid('uid');
            $table->unique(['name'], 'livehandseo_state_0');
        });
        $this->parts();
    }

    private function parts(): void
    {
        foreach (self::PARTS as $file) {
            (require $file)->up();
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::PARTS) as $file) {
            (require $file)->down();
        }
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
