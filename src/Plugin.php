<?php

namespace livehand\seo;

use Craft;
use craft\events\ConfigEvent;
use craft\services\ProjectConfig;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\controllers\PluginsController;
use craft\controllers\pluginstore\InstallController;
use craft\controllers\TemplatesController;
use craft\elements\Asset;
use craft\events\DefineHtmlEvent;
use craft\events\DeleteElementEvent;
use craft\events\ElementEvent;
use craft\events\ExceptionEvent;
use craft\events\PluginEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterCpNavItemsEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\events\TemplateEvent;
use craft\helpers\ElementHelper;
use craft\helpers\Html;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\helpers\UrlHelper;
use craft\queue\jobs\FindAndReplace;
use craft\services\Categories;
use craft\services\Dashboard;
use craft\services\Elements;
use craft\services\Entries;
use craft\services\Fields;
use craft\services\Gc;
use craft\services\Plugins;
use craft\services\UserPermissions;
use craft\web\ErrorHandler;
use craft\web\Response;
use craft\web\twig\variables\Cp;
use craft\web\UrlManager;
use craft\web\View;
use livehand\seo\fields\SeoField;
use livehand\seo\gql\GraphQl;
use livehand\seo\db\Table;
use livehand\seo\helpers\ChecksSidebar;
use livehand\seo\helpers\FailSafe;
use livehand\seo\helpers\Jobs;
use livehand\seo\helpers\RedirectsSidebar;
use livehand\seo\integrations\FeedMe;
use livehand\seo\mcp\SeoTools;
use livehand\seo\models\Settings;
use livehand\seo\services\AiTraffic;
use livehand\seo\services\BotVerification;
use livehand\seo\services\BulkEditor;
use livehand\seo\services\CategoryConversion;
use livehand\seo\services\Crawl;
use livehand\seo\services\Defaults;
use livehand\seo\services\Dependencies;
use livehand\seo\services\Doctor;
use livehand\seo\services\Documents;
use livehand\seo\services\Identity;
use livehand\seo\services\IndexNow;
use livehand\seo\services\Llms;
use livehand\seo\services\Markdown;
use livehand\seo\services\NotFoundLog;
use livehand\seo\services\Overview;
use livehand\seo\services\Findings;
use livehand\seo\services\FullText;
use livehand\seo\services\GetFound;
use livehand\seo\services\RedirectChecks;
use livehand\seo\services\RedirectImports;
use livehand\seo\services\SeomateImport;
use livehand\seo\services\NewsSitemap;
use livehand\seo\services\Setup;
use livehand\seo\services\SiteFiles;
use livehand\seo\services\Schedule;
use livehand\seo\services\SiteState;
use livehand\seo\services\SettingsTransfer;
use livehand\seo\services\Videos;
use livehand\seo\services\SeomaticImport;
use livehand\seo\services\EtherImport;
use livehand\seo\services\Redirects;
use livehand\seo\services\Sitemaps;
use livehand\seo\services\TemplatePages;
use livehand\seo\engine\SiteFiles\SiteFile;
use livehand\seo\web\twig\CpExtension;
use livehand\seo\web\twig\Extension;
use livehand\seo\widgets\DoctorWidget;
use livehand\seo\widgets\OverviewWidget;
use livehand\seo\sources\PageSources;
use yii\base\ActionEvent;
use yii\base\Application;
use yii\base\Controller;
use yii\base\Event;
use yii\caching\TagDependency;
use yii\queue\ExecEvent;
use yii\queue\PushEvent;
use yii\queue\Queue;

/**
 * LiveHand SEO for Craft CMS 5.
 *
 * This adapter stays thin: it maps Craft elements and sites onto the
 * framework-agnostic core (livehand/seo-core), stores what the core
 * computes, and serves it. SEO logic belongs in the core.
 *
 * @method static Plugin getInstance()
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const EDITION_STANDARD = 'standard';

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
    public const NAV_SUBNAV_OVERVIEW = 'seo-overview';
    public const NAV_SUBNAV_ISSUES = 'seo-issues';
    public const NAV_SUBNAV_BULK = 'seo-bulk';
    public const NAV_SUBNAV_PAGES = 'seo-pages';
    public const NAV_SUBNAV_DOCTOR = 'seo-doctor';
    public const NAV_SUBNAV_DEFAULTS = 'seo-defaults';
    public const NAV_SUBNAV_IDENTITY = 'seo-identity';
    public const NAV_SUBNAV_SITEMAPS = 'seo-sitemaps';
    public const NAV_SUBNAV_CRAWL = 'seo-crawl';
    public const NAV_SUBNAV_LLMS = 'seo-llms';
    public const NAV_SUBNAV_REDIRECTS = 'seo-redirects';
    public const NAV_SUBNAV_NOT_FOUND = 'seo-404s';
    public const NAV_SUBNAV_TRAFFIC = 'seo-ai-traffic';
    public const NAV_SUBNAV_SETUP = 'seo-setup';
    public const NAV_SUBNAV_SITE_FILES = 'seo-site-files';

    public string $schemaVersion = '1.0.24';
    public bool $hasCpSettings = true;

    /** No nav item of its own: the plugin joins the shared "LiveHand" item (see registerCpNav()). */
    public bool $hasCpSection = false;

    public static function editions(): array
    {
        return [self::EDITION_STANDARD];
    }

    public static function config(): array
    {
        return [
            'components' => [
                'documents' => Documents::class,
                'defaults' => Defaults::class,
                'sitemaps' => Sitemaps::class,
                'newsSitemap' => NewsSitemap::class,
                'crawl' => Crawl::class,
                'llms' => Llms::class,
                'markdown' => Markdown::class,
                'fullText' => FullText::class,
                'identity' => Identity::class,
                'dependencies' => Dependencies::class,
                'redirects' => Redirects::class,
                'redirectImports' => RedirectImports::class,
                'seomaticImport' => SeomaticImport::class,
                'etherImport' => EtherImport::class,
                'seomateImport' => SeomateImport::class,
                'notFoundLog' => NotFoundLog::class,
                'redirectChecks' => RedirectChecks::class,
                'findings' => Findings::class,
                'doctor' => Doctor::class,
                'indexNow' => IndexNow::class,
                'aiTraffic' => AiTraffic::class,
                'botVerification' => BotVerification::class,
                'bulkEditor' => BulkEditor::class,
                'setup' => Setup::class,
                'siteFiles' => SiteFiles::class,
                'videos' => Videos::class,
                'schedule' => Schedule::class,
                'siteState' => SiteState::class,
                'settingsTransfer' => SettingsTransfer::class,
                'overview' => Overview::class,
                'getFound' => GetFound::class,
                'templatePages' => TemplatePages::class,
            ],
        ];
    }

    /** Whether this request disabled or uninstalled the plugin. */
    private bool $isTurnedOff = false;

    /**
     * Changes some of the plugin's settings. Craft stores only the ones it's
     * given, so the others that are stored go with them.
     *
     * @param array<string, mixed> $changes
     */
    public function changeSettings(array $changes): bool
    {
        $settings = $this->getSettings();
        $changes = array_filter($changes, static fn(mixed $value, string $key): bool => $settings->$key !== $value, ARRAY_FILTER_USE_BOTH);
        if ($changes === []) {
            return true;
        }
        $stored = Craft::$app->getProjectConfig()->get(ProjectConfig::PATH_PLUGINS . '.' . $this->id . '.settings');
        // Craft packs arrays with keys (xDefaultSites) for project config.
        $stored = is_array($stored) ? ProjectConfigHelper::unpackAssociativeArrays($stored) : [];

        return Craft::$app->getPlugins()->savePluginSettings($this, array_merge($stored, $changes));
    }

    /** Whether project config didn't know the plugin yet when it was installed. */
    private bool $isNewInstall = false;

    /**
     * An install that follows project config (a deploy, a new copy of the
     * site) keeps the settings written there. Asked before Craft adds the
     * plugin: a site without YAML files would find it there afterwards.
     */
    protected function afterInstall(): void
    {
        parent::afterInstall();
        $this->isNewInstall = FailSafe::run('looking for the settings of an earlier install', function(): bool {
            $projectConfig = Craft::$app->getProjectConfig();

            return !$projectConfig->getIsApplyingExternalChanges()
                && $projectConfig->get(ProjectConfig::PATH_PLUGINS . '.' . $this->id, true) === null;
        }, false);
    }

    /**
     * Settings a new install starts with that an existing one doesn't get
     * from an update. After the install: Craft writes the plugin's place in
     * project config last, over anything saved during it.
     */
    private function startNewInstall(): void
    {
        if ($this->isNewInstall) {
            $this->changeSettings(['largeImagePreviews' => true]);
        }
    }

    /**
     * Shows someone who installed the plugin in the control panel the way to
     * its setup. The Plugin Store's installer ends where a plugin redirects
     * to; the plugin settings return to their list, with a message.
     */
    private function pointToSetup(): void
    {
        $controller = Craft::$app->controller;
        if (!$this->getSetup()->shouldOffer()) {
            return;
        }
        $url = UrlHelper::cpUrl('livehand/seo/setup');
        if ($controller instanceof InstallController) {
            Craft::$app->getResponse()->redirect($url);
        } elseif ($controller instanceof PluginsController && !Craft::$app->getRequest()->getAcceptsJson()) {
            $controller->on(Controller::EVENT_AFTER_ACTION, fn() => Craft::$app->getSession()->setSuccess(
                Craft::t('livehand-seo', '{name} is installed.', ['name' => $this->productName()]),
                ['details' => Html::a(Craft::t('livehand-seo', 'Set it up'), $url)],
            ));
        }
    }

    public function init(): void
    {
        parent::init();

        $this->registerFieldTypes();
        $this->registerWidgetTypes();
        $this->registerPermissions();
        $this->registerElementListeners();
        $this->registerFindAndReplace();
        // Our own jobs that fail for good show on the overview.
        Event::on(Queue::class, Queue::EVENT_AFTER_ERROR, [Overview::class, 'recordJobFailure']);
        $this->getDefaults()->registerProjectConfigHandlers();
        $this->getIdentity()->registerProjectConfigHandlers();
        $this->getSitemaps()->registerProjectConfigHandlers();
        $this->getNewsSitemap()->registerProjectConfigHandlers();
        $this->getCrawl()->registerProjectConfigHandlers();
        if ($this->hasFeature(Feature::GraphQl)) {
            GraphQl::register();
        }
        $this->registerMcpTools();
        $this->registerTurnOff();
        Event::on(Plugins::class, Plugins::EVENT_AFTER_INSTALL_PLUGIN, function(PluginEvent $event): void {
            if ($event->plugin === $this) {
                FailSafe::run('the settings of a new install', fn() => $this->startNewInstall());
                FailSafe::run('the way to the setup', fn() => $this->pointToSetup());
            }
        });

        // Request-dependent setup waits until Craft is fully initialized.
        Craft::$app->onInit(function(): void {
            $request = Craft::$app->getRequest();
            if ($request->getIsConsoleRequest()) {
                CategoryConversion::register();
            }
            if ($request->getIsSiteRequest()) {
                $this->registerFrontend();
            } elseif ($request->getIsCpRequest()) {
                Craft::$app->getView()->registerTwigExtension(new CpExtension());
                $this->registerCpRoutes();
                $this->registerCpNav();
                $this->registerSidebar();
            }

            // After a plugin update, re-resolve pages stored under the old
            // rules. Checked at the end of CP and console requests (so it
            // also runs after `craft up` applies migrations), never on the
            // front end. The same goes for sites whose address changed
            // without a save (an environment variable, a copied database).
            if ($request->getIsCpRequest() || $request->getIsConsoleRequest()) {
                Craft::$app->on(Application::EVENT_AFTER_REQUEST, function(): void {
                    if ($this->isTurnedOff) {
                        return;
                    }
                    $this->getDocuments()->refreshIfRulesChanged();
                    FailSafe::run('checking for changed sites', fn() => $this->getSiteState()->refreshIfSitesChanged());
                });
            }

            // The Doctor's daily run, queued from the control panel when
            // someone signed in is using it (see Doctor::startIfDue()).
            if ($request->getIsCpRequest()) {
                Craft::$app->on(Application::EVENT_AFTER_REQUEST, function(): void {
                    if (!$this->isTurnedOff && $this->isReadyForRequests() && !Craft::$app->getUser()->getIsGuest()) {
                        FailSafe::run('clearing old crawler addresses', fn() => $this->getBotVerification()->pruneIfDue());
                        $this->getDoctor()->startIfDue();
                        // Scheduled refreshes whose job was lost (a cleared queue).
                        $this->getSchedule()->catchUp();
                    }
                });
            }
        });
    }

    /**
     * Notices the plugin being disabled or uninstalled, in the control
     * panel, on the command line or by applied project config (for which
     * Craft fires no plugin event). An uninstall doesn't touch the project
     * config if its files don't know the plugin, so that has its event too.
     *
     * Its waiting jobs go: Craft can't run them without the plugin. Saves
     * made while it's off don't reach it either, so what the pages were
     * made with is forgotten, and every page is refreshed once when the
     * plugin is back (see SiteState).
     */
    private function registerTurnOff(): void
    {
        $path = ProjectConfig::PATH_PLUGINS . '.' . $this->id;
        $clear = function(): void {
            if (!$this->isTurnedOff) {
                return; // turned on again in the same request
            }
            FailSafe::run('clearing its background jobs', static fn() => Jobs::releaseAll());
            // Uninstalling has dropped the table by now.
            if (Craft::$app->getDb()->tableExists(Table::BOT_CHECKS)) {
                FailSafe::run('clearing pending crawler addresses', fn() => $this->getBotVerification()->abandonPending());
            }
            if (Craft::$app->getDb()->tableExists(Table::STATE)) {
                FailSafe::run('forgetting the sites’ state', fn() => $this->getSiteState()->forget());
            }
        };
        $setTurnedOff = function(bool $isTurnedOff) use ($clear): void {
            if ($isTurnedOff === $this->isTurnedOff) {
                return;
            }
            $this->isTurnedOff = $isTurnedOff;
            if ($isTurnedOff) {
                $clear();
                // Again at the end: the rest of this request can still queue some.
                Craft::$app->on(Application::EVENT_AFTER_REQUEST, $clear);
            }
        };
        foreach ([ProjectConfig::EVENT_ADD_ITEM, ProjectConfig::EVENT_UPDATE_ITEM, ProjectConfig::EVENT_REMOVE_ITEM] as $configEvent) {
            Craft::$app->getProjectConfig()->on($configEvent, function(ConfigEvent $event) use ($path, $setTurnedOff): void {
                $isEnabled = match ($event->path) {
                    $path => is_array($event->newValue) && !empty($event->newValue['enabled']),
                    "$path.enabled" => !empty($event->newValue),
                    default => null,
                };
                if ($isEnabled !== null) {
                    $setTurnedOff(!$isEnabled);
                }
            });
        }
        Event::on(Plugins::class, Plugins::EVENT_AFTER_UNINSTALL_PLUGIN, function(PluginEvent $event) use ($setTurnedOff): void {
            if ($event->plugin === $this) {
                $setTurnedOff(true);
            }
        });
    }

    public function getDocuments(): Documents
    {
        /** @var Documents */
        return $this->get('documents');
    }

    public function getDefaults(): Defaults
    {
        /** @var Defaults */
        return $this->get('defaults');
    }

    public function getSiteState(): SiteState
    {
        /** @var SiteState */
        return $this->get('siteState');
    }

    public function getSitemaps(): Sitemaps
    {
        /** @var Sitemaps */
        return $this->get('sitemaps');
    }

    public function getNewsSitemap(): NewsSitemap
    {
        /** @var NewsSitemap */
        return $this->get('newsSitemap');
    }

    public function getSiteFiles(): SiteFiles
    {
        /** @var SiteFiles */
        return $this->get('siteFiles');
    }

    public function getIndexNow(): IndexNow
    {
        /** @var IndexNow */
        return $this->get('indexNow');
    }

    public function getOverview(): Overview
    {
        /** @var Overview */
        return $this->get('overview');
    }

    public function getGetFound(): GetFound
    {
        /** @var GetFound */
        return $this->get('getFound');
    }

    public function getTemplatePages(): TemplatePages
    {
        /** @var TemplatePages */
        return $this->get('templatePages');
    }

    public function getAiTraffic(): AiTraffic
    {
        /** @var AiTraffic */
        return $this->get('aiTraffic');
    }

    public function getBotVerification(): BotVerification
    {
        /** @var BotVerification */
        return $this->get('botVerification');
    }

    public function getBulkEditor(): BulkEditor
    {
        /** @var BulkEditor */
        return $this->get('bulkEditor');
    }

    public function getCrawl(): Crawl
    {
        /** @var Crawl */
        return $this->get('crawl');
    }

    public function getLlms(): Llms
    {
        /** @var Llms */
        return $this->get('llms');
    }

    public function getMarkdown(): Markdown
    {
        /** @var Markdown */
        return $this->get('markdown');
    }

    public function getFullText(): FullText
    {
        /** @var FullText */
        return $this->get('fullText');
    }

    public function getDependencies(): Dependencies
    {
        /** @var Dependencies */
        return $this->get('dependencies');
    }

    public function getRedirects(): Redirects
    {
        /** @var Redirects */
        return $this->get('redirects');
    }

    public function getRedirectImports(): RedirectImports
    {
        /** @var RedirectImports */
        return $this->get('redirectImports');
    }

    public function getSeomaticImport(): SeomaticImport
    {
        /** @var SeomaticImport */
        return $this->get('seomaticImport');
    }

    public function getEtherImport(): EtherImport
    {
        /** @var EtherImport */
        return $this->get('etherImport');
    }

    public function getSeomateImport(): SeomateImport
    {
        /** @var SeomateImport */
        return $this->get('seomateImport');
    }

    public function getSetup(): Setup
    {
        /** @var Setup */
        return $this->get('setup');
    }

    public function getNotFoundLog(): NotFoundLog
    {
        /** @var NotFoundLog */
        return $this->get('notFoundLog');
    }

    public function getRedirectChecks(): RedirectChecks
    {
        /** @var RedirectChecks */
        return $this->get('redirectChecks');
    }

    public function getFindings(): Findings
    {
        /** @var Findings */
        return $this->get('findings');
    }

    public function getSettingsTransfer(): SettingsTransfer
    {
        /** @var SettingsTransfer */
        return $this->get('settingsTransfer');
    }

    public function getVideos(): Videos
    {
        /** @var Videos */
        return $this->get('videos');
    }

    public function getSchedule(): Schedule
    {
        /** @var Schedule */
        return $this->get('schedule');
    }

    public function getDoctor(): Doctor
    {
        /** @var Doctor */
        return $this->get('doctor');
    }

    public function getIdentity(): Identity
    {
        /** @var Identity */
        return $this->get('identity');
    }

    /** What the control panel calls the nav item: the agency's name for it, else LiveHand. */
    public function cpName(): string
    {
        $name = $this->getSettings()->cpName;

        return $name !== '' && $this->hasFeature(Feature::WhiteLabel) ? $name : 'LiveHand';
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

    /** The only edition check code should use. See Feature. */
    public function hasFeature(Feature $feature): bool
    {
        return $this->is($feature->minimumEdition(), '>=');
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('livehand-seo/_settings', [
            'plugin' => $this,
            'settings' => $this->getSettings(),
            'suggestedIndexNowKey' => \livehand\seo\engine\Sitemap\IndexNow::generateKey(),
            'whiteLabel' => $this->hasFeature(Feature::WhiteLabel),
            'verifiedBots' => $this->hasFeature(Feature::VerifiedBotLog),
            'configFile' => Craft::$app->getConfig()->getConfigFromFile($this->handle),
            // How often known crawlers asked for these, every site (the evidence badges).
            'llmsRequests' => $this->getAiTraffic()->requestsOf(\livehand\seo\engine\Analytics\RequestKind::Llms, null),
            'markdownRequests' => $this->getAiTraffic()->requestsOf(\livehand\seo\engine\Analytics\RequestKind::Markdown, null),
        ]);
    }

    /** False before the plugin's tables exist (installing or updating). */
    private function isReadyForRequests(): bool
    {
        return Craft::$app->getIsInstalled() && $this->isInstalled && !Craft::$app->getPlugins()->isPluginUpdatePending($this);
    }

    private function registerWidgetTypes(): void
    {
        Event::on(Dashboard::class, Dashboard::EVENT_REGISTER_WIDGET_TYPES, function(RegisterComponentTypesEvent $event): void {
            $event->types[] = OverviewWidget::class;
            $event->types[] = DoctorWidget::class;
        });
    }

    private function registerFieldTypes(): void
    {
        Event::on(Fields::class, Fields::EVENT_REGISTER_FIELD_TYPES, function(RegisterComponentTypesEvent $event): void {
            $event->types[] = SeoField::class;
        });
    }

    /**
     * Only permissions something checks are registered, so none sits in the
     * user screens doing nothing.
     */
    private function registerPermissions(): void
    {
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $event): void {
            $event->permissions[] = [
                'heading' => $this->productName(),
                'permissions' => [
                    self::PERMISSION_SETTINGS => ['label' => Craft::t('livehand-seo', 'Manage SEO settings')],
                    self::PERMISSION_DEFAULTS => ['label' => Craft::t('livehand-seo', 'Edit SEO defaults for sections and entry types')],
                    self::PERMISSION_REDIRECTS => ['label' => Craft::t('livehand-seo', 'Manage redirects')],
                    self::PERMISSION_ISSUES => ['label' => Craft::t('livehand-seo', 'View SEO issues')],
                    self::PERMISSION_TRAFFIC => ['label' => Craft::t('livehand-seo', 'View AI traffic')],
                    self::PERMISSION_BULK => ['label' => Craft::t('livehand-seo', 'Use the bulk SEO editor (on pages they can edit)')],
                    self::PERMISSION_PAGES => ['label' => Craft::t('livehand-seo', 'Edit pages without an entry')],
                ],
            ];
        });
    }

    /**
     * A nested entry (a Matrix block) without an address of its own: saving
     * it refreshes its page, and nothing else (redirects, the 404 log,
     * pages that show it) needs to know.
     */
    private static function isBlock(ElementInterface $element): bool
    {
        return $element instanceof NestedElementInterface && $element->getOwnerId() !== null && ($element->uri === null || $element->uri === '');
    }

    /**
     * Precompute on save: every save queues a re-resolve of that element in
     * that site. During propagation the event fires once per site. Pages
     * that show the element (breadcrumbs, social images) follow it; see
     * Dependencies.
     */
    private function registerElementListeners(): void
    {
        $changed = function(ElementEvent $event, bool $ownDocument, bool $always = false): void {
            // A save can withdraw all translations before their queue jobs run.
            // Not a draft's: they're saved while someone types, and aren't public.
            if ($event->element::hasUris() && !ElementHelper::isDraftOrRevision($event->element)) {
                $invalidate = static fn() => FailSafe::run('invalidating public text', static fn() => Llms::invalidateFull());
                $invalidate();
                // Another reader can still approve the old page until commit.
                $db = Craft::$app->getDb();
                if ($db->getTransaction() !== null) {
                    $db->onAfterTransaction($invalidate);
                }
            }
            if ($ownDocument) {
                $this->getDocuments()->enqueue($event->element);
            }
            // A Matrix block (a nested entry without an address of its own)
            // refreshes its page above; no page shows the block itself.
            if (self::isBlock($event->element)) {
                return;
            }
            if (!$this->getDependencies()->handleChanged($event->element, $always)) {
                // Saved without a change to its title, address, status or
                // file (a resave, a field only its own page shows).
                return;
            }
            // Its address or status can change what a redirect or canonical
            // URL leads to: the cached reports are dropped at the end of the request.
            if ($event->element::hasUris()) {
                $this->getRedirectChecks()->invalidateLater();
            }
            if ($event->element instanceof Asset) {
                $this->getIdentity()->handleAssetChanged($event->element);
                $this->getDefaults()->handleAssetChanged($event->element);
                // Cached heads for pages without an element can show an
                // asset (the site's default image).
                TagDependency::invalidate(Craft::$app->getCache(), Documents::PAGE_HEAD_TAG);
                GraphQl::invalidateCaches();
            }
        };

        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, fn(ElementEvent $event) => $changed($event, true));
        Event::on(Elements::class, Elements::EVENT_AFTER_RESTORE_ELEMENT, fn(ElementEvent $event) => $changed($event, true, true));
        // A deleted element's rows go with it when it's deleted for good
        // (foreign keys); a trashed one keeps them, so they're removed here.
        Event::on(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, function(ElementEvent $event) use ($changed): void {
            $this->getDocuments()->forgetDeleted($event->element);
            $changed($event, false, true);
        });
        // Moving a page in a structure (or renaming a parent) rewrites URIs
        // without saving the elements, so this is the only notice they get.
        Event::on(Elements::class, Elements::EVENT_AFTER_UPDATE_SLUG_AND_URI, fn(ElementEvent $event) => $changed($event, true));

        // Automatic redirects: read the URI before each save or URI update
        // (the database still has the old one), compare after.
        Event::on(Elements::class, Elements::EVENT_BEFORE_SAVE_ELEMENT, fn(ElementEvent $event) => self::isBlock($event->element) || $this->getRedirects()->beforeUriChange($event->element));
        Event::on(Elements::class, Elements::EVENT_BEFORE_UPDATE_SLUG_AND_URI, fn(ElementEvent $event) => self::isBlock($event->element) || $this->getRedirects()->beforeUriChange($event->element));
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, fn(ElementEvent $event) => self::isBlock($event->element) || $this->getRedirects()->afterUriChange($event->element));
        Event::on(Elements::class, Elements::EVENT_AFTER_UPDATE_SLUG_AND_URI, fn(ElementEvent $event) => self::isBlock($event->element) || $this->getRedirects()->afterUriChange($event->element));

        // A page now answers at an address in the 404 log.
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, fn(ElementEvent $event) => self::isBlock($event->element) || $this->getNotFoundLog()->afterElementUri($event->element));
        Event::on(Elements::class, Elements::EVENT_AFTER_UPDATE_SLUG_AND_URI, fn(ElementEvent $event) => self::isBlock($event->element) || $this->getNotFoundLog()->afterElementUri($event->element));

        // A deleted page's addresses go into the 404 log right away (read
        // before the delete, written after); restoring it takes them out.
        Event::on(Elements::class, Elements::EVENT_BEFORE_DELETE_ELEMENT, fn(DeleteElementEvent $event) => $this->getNotFoundLog()->beforeElementDelete($event->element));
        Event::on(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, fn(ElementEvent $event) => $this->getNotFoundLog()->afterElementDelete($event->element));
        // The same for one which is only taken off one site.
        Event::on(Elements::class, Elements::EVENT_BEFORE_DELETE_FOR_SITE, fn(ElementEvent $event) => $this->getNotFoundLog()->beforeElementDelete($event->element, (int)$event->element->siteId));
        Event::on(Elements::class, Elements::EVENT_AFTER_DELETE_FOR_SITE, fn(ElementEvent $event) => $this->getNotFoundLog()->afterElementDelete($event->element));
        Event::on(Elements::class, Elements::EVENT_AFTER_RESTORE_ELEMENT, fn(ElementEvent $event) => $this->getNotFoundLog()->afterElementRestore($event->element));

        // Old 404s are forgotten with Craft's garbage collection.
        Event::on(Gc::class, Gc::EVENT_RUN, fn() => $this->getNotFoundLog()->prune());
        Event::on(Gc::class, Gc::EVENT_RUN, fn() => $this->getRedirects()->markAutomatic());
        // So are AI traffic counts.
        Event::on(Gc::class, Gc::EVENT_RUN, fn() => $this->getAiTraffic()->prune());
        // New pages without an entry that are gone again make room for others.
        Event::on(Gc::class, Gc::EVENT_RUN, fn() => $this->getTemplatePages()->prune());
        // Pages trashed some other way than one at a time.
        Event::on(Gc::class, Gc::EVENT_RUN, fn() => $this->getDocuments()->forgetTrashed());
        // Cached heads of pages without an element read the plugin's project
        // config: dropped when any of it changes (saved here, or applied from YAML).
        foreach ([ProjectConfig::EVENT_ADD_ITEM, ProjectConfig::EVENT_UPDATE_ITEM, ProjectConfig::EVENT_REMOVE_ITEM] as $configEvent) {
            Craft::$app->getProjectConfig()->on($configEvent, function(ConfigEvent $event): void {
                // A layout may have changed without touching SEO settings.
                $this->getFullText()->forget();
                if (str_starts_with($event->path, 'livehandSeo')) {
                    TagDependency::invalidate(Craft::$app->getCache(), Documents::PAGE_HEAD_TAG);
                }
            });
        }
        // Scheduled refreshes whose job was lost, and held pings nobody will take.
        Event::on(Gc::class, Gc::EVENT_RUN, function(): void {
            $this->getSchedule()->catchUp();
            $this->getSchedule()->prune();
        });

        // Sitemap file names and llms.txt headings come from sections and
        // category groups; deleting a section trashes its entries without
        // telling anyone.
        $structureChanged = function(): void {
            $this->getSitemaps()->invalidateAll();
            // A deleted section or group's pages are trashed without an event each.
            $this->getDocuments()->forgetTrashed();
        };
        Event::on(Entries::class, Entries::EVENT_AFTER_SAVE_SECTION, $structureChanged);
        Event::on(Entries::class, Entries::EVENT_AFTER_DELETE_SECTION, $structureChanged);
        Event::on(Categories::class, Categories::EVENT_AFTER_SAVE_GROUP, $structureChanged);
        Event::on(Categories::class, Categories::EVENT_AFTER_DELETE_GROUP, $structureChanged);

        // Other plugins' pages, when installed: their groups (sitemap
        // names), and changes that save no element (Commerce stock).
        foreach (PageSources::known() as $source) {
            $source->registerListeners($structureChanged);
        }

        // Feed Me, when installed: map feeds onto the SEO field's parts.
        FeedMe::registerListeners();

        // Site changes (name, URL, language…): see Defaults::handleChangedCraftSite().
        Event::on(\craft\services\Sites::class, \craft\services\Sites::EVENT_AFTER_DELETE_SITE, fn(\craft\events\DeleteSiteEvent $event) => $this->getDefaults()->handleDeletedCraftSite($event->site));
    }

    /**
     * Craft's Find and Replace rewrites titles and content in the database
     * without saving the elements, so nothing says which pages it changed:
     * once its last job is done, every page is looked at again. Merging two
     * elements queues such jobs too, which mostly find nothing.
     */
    private function registerFindAndReplace(): void
    {
        $isContinued = false;
        Event::on(Queue::class, Queue::EVENT_BEFORE_EXEC, static function() use (&$isContinued): void {
            $isContinued = false;
        });
        Event::on(Queue::class, Queue::EVENT_AFTER_PUSH, static function(PushEvent $event) use (&$isContinued): void {
            // The running job hands what's left to a job of its own.
            if ($event->job instanceof FindAndReplace && $event->job->batchIndex > 0) {
                $isContinued = true;
            }
        });
        // One that fails halfway has changed pages too.
        $done = function(ExecEvent $event) use (&$isContinued): void {
            $job = $event->job;
            if ($job instanceof FindAndReplace && !$isContinued && ($job->itemOffset > 0 || $job->batchIndex > 0)) {
                FailSafe::run('refreshing pages after Find and Replace', fn() => $this->getSiteState()->recover());
            }
        };
        Event::on(Queue::class, Queue::EVENT_AFTER_EXEC, $done);
        Event::on(Queue::class, Queue::EVENT_AFTER_ERROR, $done);
    }

    /**
     * Read-only tools for Craft's MCP server, which Craft 5.12 added. On
     * earlier versions there's nothing to register with.
     */
    private function registerMcpTools(): void
    {
        if (!class_exists(\craft\services\Mcp::class) || !$this->hasFeature(Feature::McpTools)) {
            return;
        }
        Event::on(\craft\services\Mcp::class, \craft\services\Mcp::EVENT_REGISTER_CAPABILITY_TYPES, function(RegisterComponentTypesEvent $event): void {
            $event->types[] = SeoTools::class;
        });
        Event::on(\craft\mcp\AdminInstructions::class, \craft\mcp\AdminInstructions::EVENT_COLLECT_INSTRUCTIONS, function(Event $event): void {
            /** @var \craft\mcp\events\CollectingAdminInstructions $event */
            $event->instructions[] = SeoTools::INSTRUCTIONS;
        });
    }

    /** The Redirects box in the sidebar of every page's edit screen. */
    private function registerSidebar(): void
    {
        Event::on(Element::class, Element::EVENT_DEFINE_SIDEBAR_HTML, function(DefineHtmlEvent $event): void {
            $element = $event->sender;
            if ($element instanceof Element) {
                $event->html .= ChecksSidebar::html($element);
                $event->html .= RedirectsSidebar::html($element);
            }
        });
    }

    /**
     * CP screens live under livehand/seo/… so the shared "LiveHand" nav item
     * (url "livehand") is highlighted on every LiveHand screen.
     */
    private function registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event): void {
            // The shared landing page; the first LiveHand plugin to load claims it.
            // It opens the first of this plugin's screens the user may see.
            $event->rules[self::NAV_URL] ??= 'livehand-seo/nav/index';
            $event->rules['livehand/seo/setup'] = 'livehand-seo/setup/index';
            $event->rules['livehand/seo/setup/<step:{slug}>'] = 'livehand-seo/setup/step';
            $event->rules['livehand/seo/overview'] = 'livehand-seo/overview/index';
            $event->rules['livehand/seo/issues'] = 'livehand-seo/issues/index';
            $event->rules['livehand/seo/doctor'] = 'livehand-seo/doctor/index';
            $event->rules['livehand/seo/defaults'] = 'livehand-seo/defaults/index';
            $event->rules['livehand/seo/defaults/sites/<siteHandle:{handle}>'] = 'livehand-seo/defaults/edit-site';
            $event->rules['livehand/seo/defaults/sites/<siteHandle:{handle}>/copy'] = 'livehand-seo/defaults/copy-site';
            $event->rules['livehand/seo/defaults/entry-types/<entryTypeId:\\d+>'] = 'livehand-seo/defaults/edit-entry-type';
            $event->rules['livehand/seo/defaults/category-groups/<groupId:\\d+>'] = 'livehand-seo/defaults/edit-category-group';
            $event->rules['livehand/seo/defaults/<segment:' . PageSources::segmentPattern() . '>/<groupId:\\d+>'] = 'livehand-seo/defaults/edit-group';
            $event->rules['livehand/seo/import/seomatic'] = 'livehand-seo/seomatic-import/index';
            $event->rules['livehand/seo/import/ether'] = 'livehand-seo/ether-import/index';
            $event->rules['livehand/seo/import/seomate'] = 'livehand-seo/seomate-import/index';
            $event->rules['livehand/seo/transfer'] = 'livehand-seo/settings-transfer/index';
            $event->rules['livehand/seo/transfer/preview'] = 'livehand-seo/settings-transfer/preview';
            $event->rules['livehand/seo/identity'] = 'livehand-seo/identity/edit';
            $event->rules['livehand/seo/identity/<groupId:\\d+>'] = 'livehand-seo/identity/edit';
            $event->rules['livehand/seo/sitemaps'] = 'livehand-seo/sitemap-viewer/index';
            $event->rules['livehand/seo/sitemaps/news'] = 'livehand-seo/sitemap-viewer/edit-news';
            $event->rules['livehand/seo/sitemaps/<siteHandle:{handle}>/custom'] = 'livehand-seo/sitemap-viewer/edit-custom';
            $event->rules['livehand/seo/sitemaps/<siteHandle:{handle}>/<name:' . self::sitemapNamePattern() . '>'] = 'livehand-seo/sitemap-viewer/group';
            $event->rules['livehand/seo/crawlers'] = 'livehand-seo/crawl/index';
            $event->rules['livehand/seo/crawlers/headers'] = 'livehand-seo/crawl/headers';
            $event->rules['livehand/seo/llms-txt'] = 'livehand-seo/llms/index';
            $event->rules['livehand/seo/full-text'] = 'livehand-seo/full-text/index';
            $event->rules['livehand/seo/site-files'] = 'livehand-seo/site-files/index';
            $event->rules['livehand/seo/site-files/<siteHandle:{handle}>'] = 'livehand-seo/site-files/edit';
            $event->rules['livehand/seo/redirects'] = 'livehand-seo/redirects/index';
            $event->rules['livehand/seo/redirects/new'] = 'livehand-seo/redirects/edit';
            $event->rules['livehand/seo/redirects/import'] = 'livehand-seo/redirects/import';
            $event->rules['livehand/seo/redirects/<redirectId:\\d+>'] = 'livehand-seo/redirects/edit';
            $event->rules['livehand/seo/404s'] = 'livehand-seo/not-found/index';
            $event->rules['livehand/seo/ai-traffic'] = 'livehand-seo/ai-traffic/index';
            $event->rules['livehand/seo/bulk'] = 'livehand-seo/bulk/index';
            $event->rules['livehand/seo/bulk/import'] = 'livehand-seo/bulk/import';
            $event->rules['livehand/seo/pages'] = 'livehand-seo/template-pages/index';
            $event->rules['livehand/seo/pages/new'] = 'livehand-seo/template-pages/new';
            $event->rules['livehand/seo/pages/<pageId:\\d+>'] = 'livehand-seo/template-pages/edit';
        });
    }

    /**
     * Adds this plugin's screens to the shared "LiveHand" nav item, creating
     * the item if no other LiveHand plugin has yet. Other LiveHand plugins
     * do the same, so there is only ever one.
     */
    private function registerCpNav(): void
    {
        Event::on(Cp::class, Cp::EVENT_REGISTER_CP_NAV_ITEMS, function(RegisterCpNavItemsEvent $event): void {
            $items = $this->cpNavItems();
            if ($items === []) {
                return;
            }

            $index = null;
            foreach ($event->navItems as $i => $item) {
                if (($item['url'] ?? null) === self::NAV_URL) {
                    $index = $i;
                    break;
                }
            }
            if ($index === null) {
                $event->navItems[] = [
                    // Named for this plugin while it's the only LiveHand
                    // plugin. A later one that shares the item renames it
                    // "LiveHand" (unless an agency renamed it).
                    'label' => $this->productName(),
                    'url' => self::NAV_URL,
                    // The LiveHand switch (one colour; Craft tints it).
                    'icon' => $this->getBasePath() . DIRECTORY_SEPARATOR . 'icon-mask.svg',
                    'subnav' => [],
                ];
                $index = array_key_last($event->navItems);
            }
            if ($this->isRenamed()) {
                // Other LiveHand plugins share the item: the agency's name wins.
                $event->navItems[$index]['label'] = $this->cpName();
            }
            foreach ($items as $key => $item) {
                $event->navItems[$index]['subnav'][$key] = $item;
                // Shown on the "LiveHand" item too, which is collapsed on other screens.
                $event->navItems[$index]['badgeCount'] = ($event->navItems[$index]['badgeCount'] ?? 0) + ($item['badgeCount'] ?? 0);
            }
        });
    }

    /**
     * The plugin's screens the current user may open, in nav order. The nav
     * and the "LiveHand" landing page both use this, so neither ever points
     * someone at a screen they'd get a 403 on.
     *
     * @return array<string, array{label: string, url: string, badgeCount?: int}>
     */
    public function cpNavItems(): array
    {
        $user = Craft::$app->getUser();
        $items = [];
        // First while there's something to set up, so the "LiveHand" landing page opens it.
        if ($this->isReadyForRequests() && $this->getSetup()->shouldOffer()) {
            // Badged after the install, until it's been opened.
            $items[self::NAV_SUBNAV_SETUP] = ['label' => Craft::t('livehand-seo', 'Set up'), 'url' => 'livehand/seo/setup', 'badgeCount' => $this->getSetup()->isNew() ? 1 : 0];
        }
        // Each area at a glance: what the "LiveHand" landing page opens once set up.
        $identity = $user->getIdentity();
        if ($identity !== null && Overview::canView($identity)) {
            $items[self::NAV_SUBNAV_OVERVIEW] = ['label' => Craft::t('livehand-seo', 'Overview'), 'url' => 'livehand/seo/overview'];
        }
        if ($user->checkPermission(self::PERMISSION_ISSUES) && $this->hasFeature(Feature::LocalChecks)) {
            $items[self::NAV_SUBNAV_ISSUES] = ['label' => Craft::t('livehand-seo', 'SEO issues'), 'url' => 'livehand/seo/issues'];
        }
        if ($user->checkPermission(self::PERMISSION_BULK) && $this->hasFeature(Feature::BulkEditor)) {
            $items[self::NAV_SUBNAV_BULK] = ['label' => Craft::t('livehand-seo', 'Bulk SEO editor'), 'url' => 'livehand/seo/bulk'];
        }
        if ($user->checkPermission(self::PERMISSION_PAGES) && $this->hasFeature(Feature::TemplatePages)) {
            $items[self::NAV_SUBNAV_PAGES] = ['label' => Craft::t('livehand-seo', 'Pages without an entry'), 'url' => 'livehand/seo/pages'];
        }
        // Everyday screens first, then the Doctor, then the ones set up once.
        if ($user->checkPermission(self::PERMISSION_REDIRECTS) && $this->hasFeature(Feature::Redirects)) {
            $items[self::NAV_SUBNAV_REDIRECTS] = ['label' => Craft::t('livehand-seo', 'Redirects'), 'url' => 'livehand/seo/redirects'];
            if ($this->hasFeature(Feature::NotFoundLog)) {
                $items[self::NAV_SUBNAV_NOT_FOUND] = ['label' => Craft::t('livehand-seo', '404s'), 'url' => 'livehand/seo/404s'];
            }
        }
        if ($user->checkPermission(self::PERMISSION_TRAFFIC) && $this->hasFeature(Feature::BotAnalytics)) {
            $items[self::NAV_SUBNAV_TRAFFIC] = ['label' => Craft::t('livehand-seo', 'AI traffic'), 'url' => 'livehand/seo/ai-traffic'];
        }
        if ($user->checkPermission(self::PERMISSION_ISSUES) && $this->hasFeature(Feature::Doctor)) {
            // Badged with the URLs the latest check found broken.
            $items[self::NAV_SUBNAV_DOCTOR] = ['label' => Craft::t('livehand-seo', 'Doctor'), 'url' => 'livehand/seo/doctor', 'badgeCount' => $this->isReadyForRequests() ? $this->getDoctor()->brokenCount() : 0];
        }
        if ($user->checkPermission(self::PERMISSION_DEFAULTS)) {
            $items[self::NAV_SUBNAV_DEFAULTS] = ['label' => Craft::t('livehand-seo', 'SEO defaults'), 'url' => 'livehand/seo/defaults'];
            $items[self::NAV_SUBNAV_IDENTITY] = ['label' => Craft::t('livehand-seo', 'Identity'), 'url' => 'livehand/seo/identity'];
            $items[self::NAV_SUBNAV_SITEMAPS] = ['label' => Craft::t('livehand-seo', 'Sitemaps'), 'url' => 'livehand/seo/sitemaps'];
        }
        if ($user->checkPermission(self::PERMISSION_SETTINGS)) {
            $items[self::NAV_SUBNAV_CRAWL] = ['label' => Craft::t('livehand-seo', 'Crawlers & AI'), 'url' => 'livehand/seo/crawlers'];
            if ($this->hasFeature(Feature::LlmsTxt)) {
                $items[self::NAV_SUBNAV_LLMS] = ['label' => Craft::t('livehand-seo', 'llms.txt'), 'url' => 'livehand/seo/llms-txt'];
            }
            if ($this->hasFeature(Feature::SiteFiles)) {
                $items[self::NAV_SUBNAV_SITE_FILES] = ['label' => Craft::t('livehand-seo', 'Site files'), 'url' => 'livehand/seo/site-files'];
            }
        }

        return $items;
    }

    /**
     * Sitemap file names: entries-{sectionHandle}, categories-{groupHandle},
     * type-{refHandle}, and each page source's, like products-{productTypeHandle}.
     */
    public static function sitemapNamePattern(): string
    {
        return '(?:' . Sitemaps::NAME_PREFIXES . '|' . PageSources::handlePattern() . ')-[A-Za-z0-9_]+';
    }

    /**
     * The front-end URLs the plugin answers, by URL rule. Also read by the
     * redirect health checks, which run where these aren't registered.
     *
     * @return array<string, string>
     */
    public function siteUrlRules(?int $siteId = null): array
    {
        $settings = $this->getSettings();
        $rules = [];
        if ($settings->sitemapsEnabled) {
            $rules['sitemap.xml'] = 'livehand-seo/sitemaps/index';
            $rules['sitemaps/<name:' . self::sitemapNamePattern() . '>-<page:\\d+>.xml'] = 'livehand-seo/sitemaps/file';
            $rules['sitemaps/' . Sitemaps::CUSTOM_NAME . '-<page:\\d+>.xml'] = 'livehand-seo/sitemaps/custom';
            if ($this->hasFeature(Feature::NewsSitemap)) {
                $rules[NewsSitemap::PATH] = 'livehand-seo/sitemaps/news';
            }
        }
        if ($settings->robotsTxtEnabled) {
            $rules['robots.txt'] = 'livehand-seo/robots/index';
        }
        if ($settings->llmsTxtEnabled && $this->hasFeature(Feature::LlmsTxt)) {
            $rules['llms.txt'] = 'livehand-seo/llms-txt/index';
            if ($settings->llmsFullTxt && $this->hasFeature(Feature::LlmsFullTxt)
                && ($siteId === null || $this->getLlms()->isFullServing(Craft::$app->getSites()->getSiteById($siteId)))
            ) {
                $rules['llms-full.txt'] = 'livehand-seo/llms-txt/full';
            }
        }
        // ads.txt and the others, only for sites that have them: on other sites
        // (and until then) a site's own template or route with that name keeps working.
        if ($this->hasFeature(Feature::SiteFiles) && $this->isReadyForRequests()) {
            foreach ($this->getSiteFiles()->servedFiles($siteId) as $file) {
                $rules[$file->path()] = 'livehand-seo/site-file/' . $file->value;
                if ($file === SiteFile::Security) {
                    $rules['security.txt'] = 'livehand-seo/site-file/legacy-security';
                }
            }
        }
        // The IndexNow key file, in each site's folder. Only this exact name
        // is claimed, so a site's own .txt files keep working.
        $indexNowKey = $this->getIndexNow()->key();
        if ($indexNowKey !== null) {
            $rules[$indexNowKey . '.txt'] = 'livehand-seo/index-now/key';
        }

        return $rules;
    }

    private function registerFrontend(): void
    {
        Craft::$app->getView()->registerTwigExtension(new Extension());

        // Only claim these URLs when the feature is on, so a site's own
        // sitemap, robots.txt or llms.txt template keeps working if it turns ours off.
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, function(RegisterUrlRulesEvent $event): void {
            $siteId = null;
            try {
                $siteId = (int)Craft::$app->getSites()->getCurrentSite()->id;
            } catch (\Throwable) {
                // No current site yet: claim what any site has, as before.
            }
            $event->rules = array_merge($event->rules, $this->siteUrlRules($siteId));
        });

        // Redirects are looked up only when Craft is about to show a 404, so
        // pages that exist never pay for them. This runs just before Craft's
        // own config/redirects.php, and stands aside for a request one of its
        // rules answers: the developer's rules win (see CraftRedirectRules).
        // The 404 log watches first: it records the request only if the
        // response finally sent is still a 404.
        Event::on(ErrorHandler::class, ErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION, function(ExceptionEvent $event): void {
            // Each fails safe: Craft's own 404 page is shown if one breaks.
            FailSafe::run('the 404 log', fn() => $this->getNotFoundLog()->watch($event->exception));
            FailSafe::run('a page without an entry', fn() => $this->getTemplatePages()->watch($event->exception));
            // A page's Markdown version (/blog/post.md) where nothing else answers.
            FailSafe::run('a Markdown version', fn() => $this->getMarkdown()->handleNotFound($event->exception));
            FailSafe::run('redirects', fn() => $this->getRedirects()->handleException($event->exception));
        });

        // A page's Markdown version at its own address, for requests that prefer it.
        Event::on(TemplatesController::class, Controller::EVENT_BEFORE_ACTION, function(ActionEvent $event): void {
            FailSafe::run('a Markdown version', fn() => $this->getMarkdown()->negotiate($event));
        });

        // Per-path X-Robots-Tag rules, on every response Craft sends for the site.
        if ($this->isReadyForRequests() && $this->hasFeature(Feature::XRobotsTagRules)) {
            Craft::$app->getResponse()->on(Response::EVENT_BEFORE_SEND, function(Event $event): void {
                if ($event->sender instanceof Response) {
                    $response = $event->sender;
                    FailSafe::run('robots headers', fn() => $this->getCrawl()->addRobotsHeaders($response));
                }
            });
        }

        // AI traffic: counted once the response is sent, for known crawlers
        // and visits AI assistants referred. Ordinary visits write nothing.
        if ($this->isReadyForRequests() && $this->getAiTraffic()->isCounting()) {
            Event::on(Response::class, Response::EVENT_AFTER_SEND, function(Event $event): void {
                if ($event->sender instanceof Response) {
                    $response = $event->sender;
                    FailSafe::run('AI traffic', fn() => $this->getAiTraffic()->afterSend($response));
                }
            });
        }

        $isInserting = $this->getSettings()->autoInjectHead;
        Event::on(View::class, View::EVENT_AFTER_RENDER_PAGE_TEMPLATE, function(TemplateEvent $event) use ($isInserting): void {
            $output = $event->output;
            $documents = $this->getDocuments();
            $event->output = FailSafe::run('the SEO tags', static fn() => $isInserting && !$documents->isHeadRendered()
                ? $documents->injectIntoPage($output)
                : $documents->namePage($output), $output);
            // Seen for the first time, or for the first time in a while.
            if (($isInserting || $documents->isHeadRendered()) && $documents->newPage() !== null) {
                FailSafe::run('noting a page without an entry', fn() => $this->getTemplatePages()->visited((string)$event->template, $output));
            }
        });
    }
}
