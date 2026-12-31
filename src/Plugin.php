<?php

declare(strict_types=1);

namespace LiveHand\Seo;

use CraftCms\Cms\Element\Events\ElementDeleted;
use CraftCms\Cms\Element\Events\ElementEditorPayloadResolving;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Element\Events\ElementSidebarHtmlResolving;
use CraftCms\Cms\Mcp\CapabilityRegistry;
use CraftCms\Cms\Plugin\Plugin as CraftPlugin;
use CraftCms\Cms\Twig\Events\TwigCreated;
use CraftCms\Cms\User\Data\Permission;
use CraftCms\Cms\View\Events\PageTemplateRendered;
use LiveHand\Seo\Field\SeoField;
use LiveHand\Seo\Publishing\Output;
use LiveHand\Seo\Publishing\Sidebar;

class Plugin extends CraftPlugin
{
    public const EDITION_STANDARD = 'standard';

    public static function editions(): array
    {
        return [self::EDITION_STANDARD];
    }

    public function hasFeature(Feature $feature): bool
    {
        return $this->is($feature->minimumEdition(), '>=');
    }

    public const PERMISSION_SETTINGS = 'livehand-seo:settings';
    public const PERMISSION_DEFAULTS = 'livehand-seo:edit-defaults';
    public const PERMISSION_REDIRECTS = 'livehand-seo:manage-redirects';
    public const PERMISSION_ISSUES = 'livehand-seo:view-issues';
    public const PERMISSION_TRAFFIC = 'livehand-seo:view-ai-traffic';
    public const PERMISSION_BULK = 'livehand-seo:bulk-edit';
    public const PERMISSION_PAGES = 'livehand-seo:edit-pages';

    /**
     * The shared "LiveHand" CP nav item. Every LiveHand plugin adds its
     * screens under this URL and as subnav items of the one shared item.
     */
    public const NAV_URL = 'livehand';

    public bool $hasCpSettings = true;
    public bool $hasReadOnlyCpSettings = true;

    protected array $styles = [
        __DIR__.'/web/assets/screens/dist/screens.css' => 'screens.css',
        __DIR__.'/web/assets/findings/dist/findings.css' => 'findings.css',
        __DIR__.'/web/assets/field/dist/field.css' => 'field.css',
    ];

    protected array $scripts = [
        __DIR__.'/web/assets/field/dist/field.js' => 'field.js',
        __DIR__.'/web/assets/screens/dist/screens.js' => 'screens.js',
    ];

    public function cpName(): string
    {
        $name = self::settings()->cpName;

        return $name !== '' && Feature::WhiteLabel->enabled() ? $name : 'LiveHand';
    }

    /** Whether an agency renamed the plugin in the control panel. */
    public function isRenamed(): bool
    {
        return $this->cpName() !== 'LiveHand';
    }

    /** What screens call the plugin itself: the agency's name, else LiveHand SEO. */
    public function productName(): string
    {
        return $this->isRenamed() ? $this->cpName() : 'LiveHand SEO';
    }

    // Existing project config must still match this legacy value.
    public string $schemaVersion = '2.0.1';

    /** This runs for every visitor, so nothing here may load a class which most requests don't need. */
    public function register(): void
    {
        $this->app->afterResolving(CapabilityRegistry::class, self::registerTools(...));
        if ($this->app->resolved(CapabilityRegistry::class)) {
            $this->app->booted(fn () => self::registerTools($this->app->make(CapabilityRegistry::class)));
        }
        // Feed Me 6 registers mappings through the compatibility API it supplies.
        // Neither its base class nor the adapter is required on a native site.
        if (class_exists(\yii\base\Event::class) && class_exists(\craft\feedme\services\Fields::class)) {
            \yii\base\Event::on(\craft\feedme\services\Fields::class, 'registerFeedMeFields', static function ($event) {
                $event->fields[] = FeedMe\SeoFieldMapping::class;
            });
        }
        foreach ([Publishing\Changes::class, Publishing\CraftChanges::class, Publishing\Later::class, Publishing\SettingsChanged::class,
            Api\DocumentLoader::class, Redirects\Redirects::class, Redirects\RedirectChecks::class,
            Redirects\NotFoundLog::class, Redirects\ElementChanges::class] as $service) {
            $this->app->scoped($service);
        }
        $this->app['router']->pushMiddlewareToGroup('craft.cp', Cp\NewInstall::class);
        // Our files answer where no route of the site does. Routes of our own would compete with those.
        $this->app['events']->listen(\Illuminate\Routing\Events\RouteMatched::class, static function ($event): void {
            // A long-lived server keeps the route, and one time is enough.
            if ($event->route->isFallback && preg_match('~\.(?:txt|xml)$~D', $event->request->decodedPath())
                && !in_array(Publishing\Files::class, $event->route->middleware(), true)) {
                $event->route->middleware(Publishing\Files::class);
            }
        });
        // The only sign that Craft has saved its config, whoever changed it.
        $this->app['events']->listen('eloquent.updated: '.\CraftCms\Cms\Shared\Models\Info::class, Publishing\SettingsChanged::class);
        // Craft reads field layouts during its own migrations, before our
        // migration can change the class stored in the database.
        spl_autoload_register(static function (string $class): void {
            if ($class === 'livehand\seo\fields\SeoField') {
                class_alias(SeoField::class, $class);
            }
        });
    }

    private static function registerTools(CapabilityRegistry $registry): void
    {
        if (Feature::McpTools->enabled()) {
            $registry->register(Api\SeoTools::class);
        }
    }

    protected array $commands = [
        Commands\DoctorCommand::class, Commands\RefreshPages::class, Commands\CheckRedirects::class,
        Commands\ExportSettings::class, Commands\ImportSettings::class,
        Commands\ImportEther::class, Commands\ImportSeomatic::class, Commands\ImportSeomate::class,
        Commands\ExportRedirects::class, Commands\ImportRedirects::class,
    ];

    protected array $widgets = [OverviewWidget::class, DoctorWidget::class];

    protected array $fieldTypes = [SeoField::class];

    protected array $gqlQueries = [Api\GraphQl::class];
    protected array $gqlTypes = [Api\Json::class];

    protected array $events = [
        \CraftCms\Cms\Gql\Events\GqlTypeFieldsResolving::class => Api\GraphQl::class,
        \CraftCms\Cms\Gql\Events\GqlSchemaComponentsResolving::class => Api\GraphQl::class,
        \CraftCms\Cms\Mcp\Events\CollectingAdminInstructions::class => Api\McpEvents::class,
        \CraftCms\Cms\Mcp\Events\DiscoveringCapability::class => Api\McpEvents::class,
        \CraftCms\Cms\Cp\Events\CpNavItemsResolving::class => Cp\Navigation::class,
        ElementEditorPayloadResolving::class => Sidebar::class,
        ElementSidebarHtmlResolving::class => Sidebar::class,
        // Which elements changed, and which pages use them.
        \CraftCms\Cms\Cache\Events\CacheTagsInvalidated::class => Publishing\Changes::class,
        \CraftCms\Cms\Entry\Events\EntryMovedToSection::class => Publishing\Changes::class,
        ElementSaved::class => [Publishing\Changes::class, Redirects\ElementChanges::class],
        ElementDeleted::class => [Publishing\Changes::class, Redirects\ElementChanges::class],
        \CraftCms\Cms\Element\Events\ElementRestored::class => [Publishing\Changes::class, Redirects\ElementChanges::class],
        \CraftCms\Cms\Element\Events\ElementSaving::class => Redirects\ElementChanges::class,
        \CraftCms\Cms\Element\Events\ElementSlugAndUriUpdated::class => Redirects\ElementChanges::class,
        \CraftCms\Cms\Element\Events\ElementDeleting::class => Redirects\ElementChanges::class,
        \CraftCms\Cms\Element\Events\ElementDeletingForSite::class => Redirects\ElementChanges::class,
        \CraftCms\Cms\Element\Events\ElementDeletedForSite::class => Redirects\ElementChanges::class,

        // Settings, and changes Craft doesn't announce for each element.
        \CraftCms\Cms\ProjectConfig\Events\ItemAdded::class => Publishing\SettingsChanged::class,
        \CraftCms\Cms\ProjectConfig\Events\ItemUpdated::class => [Publishing\SettingsChanged::class, Background\TurnedOff::class],
        \CraftCms\Cms\ProjectConfig\Events\ItemRemoved::class => [Publishing\SettingsChanged::class, Background\TurnedOff::class],
        \CraftCms\Cms\Plugin\Events\PluginUninstalled::class => Background\TurnedOff::class,
        \CraftCms\Cms\Field\Events\FieldMergeFromCompleted::class => Publishing\CraftChanges::class,
        \CraftCms\Cms\Site\Events\PrimarySiteChanged::class => Publishing\CraftChanges::class,
        \Illuminate\Queue\Events\JobProcessing::class => Publishing\CraftChanges::class,
        \Illuminate\Queue\Events\JobQueued::class => Publishing\CraftChanges::class,
        \Illuminate\Queue\Events\JobProcessed::class => Publishing\CraftChanges::class,
        \Illuminate\Queue\Events\JobFailed::class => [Publishing\CraftChanges::class, Cp\Overview::class],
        \Illuminate\Console\Events\CommandFinished::class => [Publishing\CraftChanges::class, Background\Maintenance::class],

        \Illuminate\Foundation\Http\Events\RequestHandled::class => Publishing\Responses::class,
        \CraftCms\Cms\GarbageCollection\Events\RunningGarbageCollection::class => [Redirects\ElementChanges::class, Cp\AiTraffic::class, Publishing\PageList::class],
        \CraftCms\Cms\View\Events\PageTemplateRendering::class => Output::class,
        PageTemplateRendered::class => Output::class,
        TwigCreated::class => Output::class,
    ];

    protected function afterInstall(): void
    {
        Cp\NewInstall::finish($this);
    }

    protected function schedule(\Illuminate\Console\Scheduling\Schedule $schedule): void
    {
        $schedule->call(static fn () => Background\Maintenance::run())->everyMinute();
        // It answers nothing: Laravel logs an error if a task answers false.
        $schedule->call(static function (): void {
            app(Background\Doctor::class)->startIfDue();
        })->hourly()->when(static fn () => Background\Maintenance::isReady());
    }

    public static function canViewOverview(): bool
    {
        return \Illuminate\Support\Facades\Gate::any([
            self::PERMISSION_ISSUES, self::PERMISSION_REDIRECTS,
            self::PERMISSION_TRAFFIC, self::PERMISSION_DEFAULTS,
        ]);
    }

    /** A long-lived worker keeps this model. Reset settings which were removed from the project config. */
    public function setSettings(array $settings): void
    {
        parent::setSettings(array_replace((new Settings())->validationData(), $settings));
    }

    /**
     * Whether it's on. Craft also runs our jobs while it's off, and a worker or a request
     * which has loaded the plugin keeps it after that.
     */
    public static function isEnabled(): bool
    {
        return app(\CraftCms\Cms\Plugin\Plugins::class)->isPluginEnabled('livehand-seo')
            && app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class)->get('plugins.livehand-seo.enabled');
    }

    public static function settings(): Settings
    {
        $settings = self::getInstance()->getSettings();
        if (!$settings instanceof Settings) {
            throw new \RuntimeException('SEO settings unavailable.');
        }

        return $settings;
    }

    protected static function createSettings(): Settings
    {
        return new Settings();
    }

    public function getSettingsRequestClass(): string
    {
        return Cp\SettingsRequest::class;
    }

    public function getReadOnlySettingsResponse(): mixed
    {
        return $this->getSettingsResponse();
    }

    public function getSettingsResponse(): mixed
    {
        abort_unless(request()->user()?->isAdmin() && \Illuminate\Support\Facades\Gate::allows(self::PERMISSION_SETTINGS), 403);

        return (new Cp\ScreenResponse())->title($this->productName())
            ->addCrumb(\CraftCms\Cms\t('Settings'), 'settings')->addCrumb(\CraftCms\Cms\t('Plugins'), 'settings/plugins')
            ->contentTemplate('livehand-seo/_settings', [
                'settings' => self::settings(),
                'suggestedIndexNowKey' => Engine\Sitemap\IndexNow::generateKey(),
                'readOnly' => !app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges,
                'groups' => app(\CraftCms\Cms\Site\SiteGroups::class)->getAllGroups(),
                'configFile' => config('craft.livehand-seo', []),
                'llmsRequests' => app(Cp\AiTraffic::class)->requestsOf(Engine\Analytics\RequestKind::Llms, null),
                'markdownRequests' => app(Cp\AiTraffic::class)->requestsOf(Engine\Analytics\RequestKind::Markdown, null),
                'verifiedBots' => Feature::VerifiedBotLog->enabled(), 'whiteLabel' => Feature::WhiteLabel->enabled(),
                'defaultsAvailable' => \Illuminate\Support\Facades\Route::has('livehand-seo.defaults'),
                'setupAvailable' => Feature::SetupWizard->enabled() && \Illuminate\Support\Facades\Route::has('livehand-seo.setup'),
                'fullTextAvailable' => (Feature::MarkdownEndpoints->enabled() || Feature::LlmsFullTxt->enabled()) && \Illuminate\Support\Facades\Route::has('livehand-seo.full-text'),
            ]);
    }

    protected function getPermissions(): array
    {
        return [
            new Permission(self::PERMISSION_SETTINGS, Cp\Text::t('Manage SEO settings')),
            new Permission(self::PERMISSION_DEFAULTS, Cp\Text::t('Edit SEO defaults for sections and entry types')),
            new Permission(self::PERMISSION_REDIRECTS, Cp\Text::t('Manage redirects')),
            new Permission(self::PERMISSION_ISSUES, Cp\Text::t('View SEO issues')),
            new Permission(self::PERMISSION_TRAFFIC, Cp\Text::t('View AI traffic')),
            new Permission(self::PERMISSION_BULK, Cp\Text::t('Use the bulk SEO editor (on pages they can edit)')),
            new Permission(self::PERMISSION_PAGES, Cp\Text::t('Edit pages without an entry')),
        ];
    }
}
