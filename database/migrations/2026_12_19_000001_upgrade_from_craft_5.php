<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LiveHand\Seo\Field\SeoField;
use LiveHand\Seo\OverviewWidget;

return new class extends Migration
{
    private const OLD_FIELD = 'livehand\seo\fields\SeoField';

    public function up(): void
    {
        foreach (['documents', 'sitemap_rows', 'dependencies', 'redirects', '404s', '404s_daily', 'findings',
            'doctor_runs', 'indexnow', 'bot_hits', 'bot_checks', 'bot_pending', 'ai_referrals', 'site_files',
            'videos', 'schedule', 'state'] as $name) {
            if (!Schema::hasTable("livehandseo_$name")) {
                throw new RuntimeException("Missing LiveHand SEO table livehandseo_$name. Restore the Craft 5 backup.");
            }
        }
        $config = app(ProjectConfig::class);
        $defaults = $config->get('livehandSeo.defaults') ?? [];
        foreach ([$defaults, ...array_values($defaults['siteOverrides'] ?? [])] as $scope) {
            if (!empty($scope['categoryGroups'])) {
                throw new RuntimeException('Category SEO defaults remain. Restore the Craft 5 backup, update LiveHand SEO to its newest 1.x version there, and convert the category groups with entrify/categories. If they’re converted already, choose an entry type for their defaults under LiveHand SEO → SEO issues. Then try the upgrade again.');
            }
        }

        foreach (['documents', 'sitemap_rows', 'redirects'] as $table) {
            $missing = DB::table("livehandseo_$table as r")
                ->leftJoin('elements as e', 'e.id', '=', 'r.elementId')
                ->whereNotNull('r.elementId')->whereNull('e.id')->value('r.elementId');
            if ($missing !== null) {
                throw new RuntimeException("LiveHand SEO $table refers to missing element $missing. Check the Craft 5 backup.");
            }
        }

        DB::transaction(function () {
            DB::table('fields')->where('type', self::OLD_FIELD)->update(['type' => SeoField::class]);
            DB::table('widgets')->where('type', 'livehand\seo\widgets\OverviewWidget')
                ->update(['type' => OverviewWidget::class]);
            DB::table('widgets')->where('type', 'livehand\seo\widgets\DoctorWidget')
                ->update(['type' => \LiveHand\Seo\DoctorWidget::class]);
            app(Fields::class)->refreshFields();
        });

        // Only the explicit upgrade writes project config. Never dispatch save
        // callbacks against a partly converted field layout.
        $this->changeProjectConfig(static function (ProjectConfig $config) {
            $muted = $config->muteEvents;
            $config->muteEvents = true;
            try {
                foreach ($config->find(static fn (array $item) => ($item['type'] ?? null) === self::OLD_FIELD) as $path => $item) {
                    $config->set("$path.type", SeoField::class);
                }
            } finally {
                $config->muteEvents = $muted;
            }
        });
    }
};
