<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LiveHand\Seo\Cp\OverviewController;
use LiveHand\Seo\Cp\RequireFeature;
use LiveHand\Seo\Feature;

// Without cached routes, every page view of the site would register these, and none uses
// them. A long-lived worker or a command does need them, whatever it starts with.
if (in_array(PHP_SAPI, ['fpm-fcgi', 'cgi-fcgi', 'apache2handler', 'litespeed'], true) && !request()->isCpRequest()) {
    return;
}

$landing = trim(Route::getLastGroupPrefix().'/livehand', '/');
if (!isset(Route::getRoutes()->get('GET')[$landing])) {
    Route::get('livehand', [OverviewController::class, 'landing']);
}
Route::get('livehand/seo', [OverviewController::class, 'index']);
Route::get('livehand/seo/overview', [OverviewController::class, 'index'])->name('livehand-seo.overview');
Route::post('livehand/seo/overview/add-widget', [OverviewController::class, 'addWidget']);
Route::post('livehand/seo/overview/mark', [OverviewController::class, 'mark'])->middleware(RequireFeature::class.':'.Feature::GetFound->value);

// Inertia fetches deferred shell props at the URL of a rendered POST.
// Give these URLs a read-only GET that never calls the form action again.
foreach ([
    'transfer/run', 'setup/save-identity', 'setup/save-defaults', 'bulk/preview-import', 'pages/create',
    'redirects/save', 'redirects/preview', 'defaults/save', 'identity/save',
    'sitemaps/save-custom', 'crawlers/save', 'crawlers/save-headers', 'llms-txt/save', 'site-files/save',
] as $path) {
    Route::get('livehand/seo/'.$path, \LiveHand\Seo\Cp\FormPage::class);
}

Route::prefix('livehand/seo/transfer')->middleware(RequireFeature::class.':'.Feature::SettingsTransfer->value)
    ->controller(\LiveHand\Seo\Cp\SettingsTransferController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('export', 'export');
        Route::post('upload', 'upload');
        Route::get('preview', 'preview');
        Route::post('run', 'run');
    });

Route::prefix('livehand/seo/import')->middleware(RequireFeature::class.':'.Feature::Importers->value)
    ->controller(\LiveHand\Seo\Cp\ImportController::class)->group(function () {
        Route::get('{source}', 'index');
        Route::post('{source}/run', 'run');
    });

Route::prefix('livehand/seo/setup')->middleware(RequireFeature::class.':'. Feature::SetupWizard->value)->controller(\LiveHand\Seo\Cp\SetupController::class)->group(function () {
    Route::get('/', 'index')->name('livehand-seo.setup');
    Route::get('{step}', 'step');
    Route::post('save-{step}', 'save');
    Route::post('preview', 'preview');
    Route::post('close', 'close');
});

Route::prefix('livehand/seo/issues')->middleware(RequireFeature::class.':'. Feature::LocalChecks->value)->controller(\LiveHand\Seo\Cp\IssuesController::class)->group(function () {
    Route::get('/', 'index')->name('livehand-seo.issues');
    Route::post('use-field', 'useField');
});

Route::prefix('livehand/seo/bulk')->middleware(RequireFeature::class.':'. Feature::BulkEditor->value)->controller(\LiveHand\Seo\Cp\BulkController::class)->group(function () {
    Route::get('/', 'index')->name('livehand-seo.bulk');
    Route::get('export', 'export');
    Route::get('import', 'import');
    Route::post('preview-import', 'previewImport');
    Route::post('run-import', 'runImport');
    Route::post('save', 'save');
    Route::post('clear', 'clear');
});

Route::prefix('livehand/seo/pages')->middleware(RequireFeature::class.':'.Feature::TemplatePages->value)
    ->controller(\LiveHand\Seo\Cp\TemplatePagesController::class)->group(function () {
        Route::get('/', 'index')->name('livehand-seo.pages');
        Route::get('new', 'new');
        Route::get('{pageId}', 'edit')->whereNumber('pageId');
        Route::post('create', 'create');
        Route::post('save', 'save');
        Route::post('preview', 'preview');
        Route::post('add', 'add');
        Route::post('ignore', 'ignore');
        Route::post('delete', 'delete');
    });

Route::prefix('livehand/seo/redirects')->middleware(RequireFeature::class.':'. Feature::Redirects->value)->controller(\LiveHand\Seo\Cp\RedirectsController::class)->group(function () {
    Route::get('/', 'index')->name('livehand-seo.redirects');
    Route::get('new', 'edit');
    Route::get('{redirectId}', 'edit')->whereNumber('redirectId');
    Route::get('import', 'import')->middleware(RequireFeature::class.':'. Feature::Importers->value);
    Route::get('export', 'export');
    Route::post('save', 'save');
    Route::post('delete', 'delete');
    Route::post('delete-many', 'deleteMany');
    Route::post('fix', 'fix');
    Route::post('fix-all', 'fixAll');
    Route::post('recheck', 'recheck');
    Route::post('test', 'test');
    Route::post('preview', 'preview')->middleware(RequireFeature::class.':'. Feature::Importers->value);
    Route::post('run-import', 'runImport')->middleware(RequireFeature::class.':'. Feature::Importers->value);
});

Route::prefix('livehand/seo/404s')->middleware([
    RequireFeature::class.':'.Feature::NotFoundLog->value,
    RequireFeature::class.':'.Feature::Redirects->value,
])->controller(\LiveHand\Seo\Cp\NotFoundController::class)->group(function () {
    Route::get('/', 'index')->name('livehand-seo.404s');
    Route::get('export', 'export');
    Route::post('ignore', 'ignore');
    Route::post('gone', 'gone');
    Route::post('delete', 'delete');
    Route::post('clear', 'clear');
});

Route::prefix('livehand/seo/ai-traffic')->middleware(RequireFeature::class.':'. Feature::BotAnalytics->value)->controller(\LiveHand\Seo\Cp\AiTrafficController::class)->group(function () {
    Route::get('/', 'index')->name('livehand-seo.ai-traffic');
    Route::get('export', 'export');
});

Route::prefix('livehand/seo/defaults')->controller(\LiveHand\Seo\Cp\DefaultsController::class)->group(function () {
    Route::get('/', 'index')->name('livehand-seo.defaults');
    Route::get('sites/{siteHandle}', 'editSite');
    Route::get('sites/{siteHandle}/copy', 'copySite')->middleware(RequireFeature::class.':'. Feature::CopySiteDefaults->value);
    Route::get('entry-types/{entryTypeId}', 'editEntryType')->whereNumber('entryTypeId');
    Route::post('save', 'save');
    Route::post('copy-site-defaults', 'copySiteDefaults')->middleware(RequireFeature::class.':'. Feature::CopySiteDefaults->value);
    Route::post('preview', 'preview');
});

Route::prefix('livehand/seo/identity')->controller(\LiveHand\Seo\Cp\IdentityController::class)->group(function () {
    Route::get('/', 'index')->name('livehand-seo.identity');
    Route::get('{groupId}', 'index')->whereNumber('groupId');
    Route::post('save', 'save');
});

Route::prefix('livehand/seo/sitemaps')->controller(\LiveHand\Seo\Cp\SitemapViewerController::class)->group(function () {
    Route::get('/', 'index')->name('livehand-seo.sitemaps');
    Route::get('news', 'editNews')->middleware(RequireFeature::class.':'.Feature::NewsSitemap->value);
    Route::get('{siteHandle}/custom', 'editCustom');
    Route::get('{siteHandle}/{name}', 'group');
    Route::post('save-news', 'saveNews')->middleware(RequireFeature::class.':'.Feature::NewsSitemap->value);
    Route::post('save-custom', 'saveCustom');
});

Route::prefix('livehand/seo/crawlers')->controller(\LiveHand\Seo\Cp\CrawlController::class)->group(function () {
    Route::get('/', 'index')->name('livehand-seo.crawlers');
    Route::get('headers', 'headers')->middleware(RequireFeature::class.':'. Feature::XRobotsTagRules->value);
    Route::post('save', 'save');
    Route::post('save-headers', 'saveHeaders')->middleware(RequireFeature::class.':'. Feature::XRobotsTagRules->value);
});

Route::prefix('livehand/seo/llms-txt')->middleware(RequireFeature::class.':'. Feature::LlmsTxt->value)->controller(\LiveHand\Seo\Cp\LlmsController::class)->group(function () {
    Route::get('/', 'index')->name('livehand-seo.llms-txt');
    Route::post('save', 'save');
});

Route::prefix('livehand/seo/site-files')->middleware(RequireFeature::class.':'. Feature::SiteFiles->value)->controller(\LiveHand\Seo\Cp\SiteFilesController::class)->group(function () {
    Route::get('/', 'index')->name('livehand-seo.site-files');
    Route::get('{siteHandle}', 'edit');
    Route::post('save', 'save');
});

Route::prefix('livehand/seo/full-text')->middleware(RequireFeature::class.':'. Feature::MarkdownEndpoints->value . ',' . Feature::LlmsFullTxt->value)->controller(\LiveHand\Seo\Cp\FullTextController::class)->group(function () {
    Route::get('/', 'index')->name('livehand-seo.full-text');
    Route::post('save', 'save');
    Route::post('preview', 'preview');
});

Route::prefix('livehand/seo/doctor')->middleware(RequireFeature::class.':'.Feature::Doctor->value)
    ->controller(\LiveHand\Seo\Cp\DoctorController::class)->group(function () {
        Route::get('/', 'index')->name('livehand-seo.doctor');
        Route::get('status', 'status');
        Route::post('run', 'run');
    });
