<?php

namespace livehand\seo\controllers;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\models\Site;
use livehand\seo\helpers\CraftRedirectRules;
use livehand\seo\helpers\Dates;
use livehand\seo\helpers\Input;
use craft\web\Controller;
use livehand\seo\Feature;
use livehand\seo\engine\Import\RedirectCsv;
use livehand\seo\engine\Redirect\MatchType;
use livehand\seo\engine\Redirect\PatternMatcher;
use livehand\seo\engine\Redirect\Redirect;
use livehand\seo\engine\Redirect\RedirectPath;
use livehand\seo\engine\Redirect\RedirectPattern;
use livehand\seo\Plugin;
use livehand\seo\services\RedirectChecks;
use livehand\seo\services\RedirectImports;
use livehand\seo\services\Redirects;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use yii\web\UploadedFile;

/**
 * LiveHand → Redirects: the list, and the form for redirects made by hand.
 * Redirects are content (stored in the database), so they can be managed
 * on the live site, unlike defaults and the identity.
 */
class RedirectsController extends Controller
{
    private const PER_PAGE = 50;

    /** Codes offered in the form, in the order shown. */
    public const STATUS_OPTIONS = [301, 302, 307, 308, 410];

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Plugin::PERMISSION_REDIRECTS);
        if (!Plugin::getInstance()->hasFeature(Feature::Redirects)) {
            throw new ForbiddenHttpException('Redirects aren’t included in this edition.');
        }
        if (in_array($action->id, ['import', 'preview', 'run-import'], true) && !Plugin::getInstance()->hasFeature(Feature::Importers)) {
            throw new ForbiddenHttpException('Importing isn’t included in this edition.');
        }

        return true;
    }

    public function actionIndex(): Response
    {
        $sites = Craft::$app->getSites();
        // Not "site": Craft adds that to every CP URL, which would make
        // "All sites" impossible to link to.
        $siteHandle = Input::text($this->request->getQueryParam('forSite', ''));
        $site = $siteHandle !== '' ? $sites->getSiteByHandle($siteHandle) : null;
        $search = Input::text($this->request->getQueryParam('search', ''));
        // ?element=ID: only the redirects that lead to that page (from its sidebar).
        $elementId = $this->request->getQueryParam('element');
        $leadingTo = is_numeric($elementId)
            ? Craft::$app->getElements()->getElementById((int)$elementId, null, $site?->id ?? $sites->getPrimarySite()->id)
            : null;
        $user = Craft::$app->getUser()->getIdentity();
        if ($leadingTo !== null && (!$leadingTo->getUrl() || $user === null || !Craft::$app->getElements()->canView($leadingTo, $user))) {
            $leadingTo = null;
        }

        $plugin = Plugin::getInstance();
        // Health checks: the cached report, and ?issue=CODE to list only those redirects.
        $checks = $plugin->getRedirectChecks();
        $report = $checks->isChecking() ? $checks->report() : null;
        $issue = Input::text($this->request->getQueryParam('issue', ''));
        $issue = $report !== null && in_array($issue, RedirectChecks::CODES, true) ? $issue : null;
        $ids = $issue !== null && $report !== null ? RedirectChecks::idsWith($report, $issue) : null;

        $total = $plugin->getRedirects()->list($site?->id, $search, 1, 0, $leadingTo, $ids)['total'];
        $pageCount = max(1, (int)ceil($total / self::PER_PAGE));
        $page = min($pageCount, max(1, (int)$this->request->getQueryParam('page', 1)));
        $rows = $plugin->getRedirects()->list($site?->id, $search, self::PER_PAGE, ($page - 1) * self::PER_PAGE, $leadingTo, $ids)['rows'];

        return $this->renderTemplate('livehand-seo/redirects/_index', [
            'rows' => array_map(fn(array $row): array => $this->present($row, $report), $rows),
            'health' => $report !== null ? $this->health($report) : null,
            'issue' => $issue,
            'issueLabel' => $issue !== null ? RedirectChecks::label($issue) : null,
            'total' => $total,
            'page' => $page,
            'pageCount' => $pageCount,
            'search' => $search,
            'site' => $site,
            'sites' => $sites->getAllSites(),
            'serving' => $plugin->getSettings()->redirectsEnabled,
            'retourActive' => $plugin->getRedirectImports()->retourActive(),
            'etherActive' => $plugin->getRedirectImports()->etherActive(),
            'otherActive' => $plugin->getRedirectImports()->activePluginNames(),
            'automatic' => $plugin->getSettings()->autoRedirects,
            'canImport' => $plugin->hasFeature(Feature::Importers),
            'leadingTo' => $leadingTo,
            // Craft's own rules, listed read-only (they win over ours).
            'craftRules' => CraftRedirectRules::forDisplay(),
        ]);
    }

    /**
     * @param array<string, mixed>|null $values posted values after a failed save
     * @param array<string, string>|null $errors
     */
    public function actionEdit(?int $redirectId = null, ?array $values = null, ?array $errors = null): Response
    {
        $row = null;
        if ($redirectId !== null) {
            $row = Plugin::getInstance()->getRedirects()->getRow($redirectId) ?? throw new NotFoundHttpException('Redirect not found');
        }
        $isAutomatic = $row !== null && Redirects::isAutomatic($row);
        $element = $row !== null ? $this->element($row) : null;
        if ($values === null) {
            $values = $row ?? $this->prefill();
            if ($element !== null) {
                // Where the page is now, unless this person may not know.
                $uri = $element ? (string)$element->uri : '';
                $values['destination'] = $uri === Element::HOMEPAGE_URI ? '' : $uri;
            }
        }
        [$from, $returnUrl] = $this->returnTo();

        $response = $this->asCpScreen()
            ->title($row === null ? Craft::t('livehand-seo', 'New redirect') : Craft::t('livehand-seo', 'Edit redirect'))
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_REDIRECTS)
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->addCrumb(Craft::t('livehand-seo', 'Redirects'), 'livehand/seo/redirects')
            ->action('livehand-seo/redirects/save')
            ->redirectUrl($returnUrl)
            ->contentTemplate('livehand-seo/redirects/_edit', [
                'redirectId' => $redirectId,
                'from' => $from,
                'back' => $from === '404s' && is_array($this->request->getParam('back')) ? $this->request->getParam('back') : [],
                'values' => $values,
                'errors' => $errors ?? [],
                'automatic' => $isAutomatic,
                'element' => $element,
                'siteOptions' => $this->siteOptions(),
                'statusOptions' => self::statusOptions(),
                'canPatterns' => Plugin::getInstance()->hasFeature(Feature::PatternRedirects),
                'matchOptions' => self::matchOptions(),
            ])
            ->metaSidebarTemplate('livehand-seo/redirects/_meta', ['values' => $values]);

        return $response;
    }

    /**
     * Where to go after saving, from the "from" param: the 404 log, or the
     * edit screen of the page whose sidebar linked here. Anything else
     * goes back to the redirects list.
     *
     * @return array{0: string|null, 1: string} the validated "from" value and the URL
     */
    private function returnTo(): array
    {
        $from = (string)$this->request->getParam('from', '');
        if ($from === '404s') {
            // Back to the same site, view, sort and page of the log.
            $back = $this->request->getParam('back');
            $params = [];
            if (is_array($back)) {
                if (is_string($back['forSite'] ?? null) && Craft::$app->getSites()->getSiteByHandle($back['forSite']) !== null) {
                    $params['forSite'] = $back['forSite'];
                }
                if (($back['view'] ?? null) === 'ignored') {
                    $params['view'] = 'ignored';
                }
                if (in_array($back['sort'] ?? null, NotFoundController::SORTS, true)) {
                    $params['sort'] = $back['sort'];
                }
                if (is_numeric($back['page'] ?? null) && (int)$back['page'] > 1) {
                    $params['page'] = (int)$back['page'];
                }
            }

            return [$from, UrlHelper::cpUrl('livehand/seo/404s', $params)];
        }
        if (preg_match('/^element:(\d+)$/', $from, $m)) {
            $siteId = $this->request->getParam('siteId');
            $element = Craft::$app->getElements()->getElementById((int)$m[1], null, is_numeric($siteId) ? (int)$siteId : null);
            $user = Craft::$app->getUser()->getIdentity();
            $url = $element !== null && $user !== null && Craft::$app->getElements()->canView($element, $user) ? $element->getCpEditUrl() : null;
            if ($url !== null && Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_REDIRECTS)) {
                return [$from, $url];
            }
        }

        return [null, 'livehand/seo/redirects'];
    }

    /**
     * A new redirect's values, prefilled from the query string (the 404 log
     * links here with the missing address, its site and a suggested page).
     *
     * @return array<string, mixed>
     */
    private function prefill(): array
    {
        $siteId = $this->request->getQueryParam('siteId');
        $siteId = is_numeric($siteId) && Craft::$app->getSites()->getSiteById((int)$siteId) !== null ? (int)$siteId : null;

        return [
            'statusCode' => 301,
            'siteId' => $siteId,
            'enabled' => true,
            'matchType' => MatchType::Exact->value,
            'priority' => 0,
            'source' => mb_substr(Input::text($this->request->getQueryParam('source', '')), 0, RedirectPath::MAX_LENGTH),
            'destination' => mb_substr(Input::text($this->request->getQueryParam('destination', '')), 0, RedirectPath::MAX_LENGTH),
        ];
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $id = $this->request->getBodyParam('redirectId');
        $siteId = $this->request->getBodyParam('siteId');
        $values = [
            'id' => $id !== null && $id !== '' ? (int)$id : null,
            'siteId' => $siteId !== null && $siteId !== '' ? (int)$siteId : null,
            'source' => Input::text($this->request->getBodyParam('source', '')),
            'destination' => Input::text($this->request->getBodyParam('destination', '')),
            'statusCode' => (int)$this->request->getBodyParam('statusCode', 301),
            'enabled' => (bool)$this->request->getBodyParam('enabled', true),
            'matchType' => Input::text($this->request->getBodyParam('matchType', MatchType::Exact->value)),
            'priority' => (int)$this->request->getBodyParam('priority', 0),
        ];
        if ($values['siteId'] !== null && Craft::$app->getSites()->getSiteById($values['siteId']) === null) {
            $values['siteId'] = null;
        }
        if ($values['id'] !== null && Plugin::getInstance()->getRedirects()->getRow($values['id']) === null) {
            throw new NotFoundHttpException('Redirect not found');
        }

        $errors = Plugin::getInstance()->getRedirects()->saveManual($values);
        if ($errors !== []) {
            return $this->asFailure(
                Craft::t('livehand-seo', 'Couldn’t save the redirect.'),
                ['errors' => $errors],
                ['values' => $values, 'errors' => $errors],
            );
        }

        return $this->asSuccess(Craft::t('livehand-seo', 'Redirect saved.'));
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $id = (int)$this->request->getRequiredBodyParam('id');
        if (!Plugin::getInstance()->getRedirects()->delete($id)) {
            throw new NotFoundHttpException('Redirect not found');
        }

        return $this->asSuccess(Craft::t('livehand-seo', 'Redirect deleted.'));
    }

    /** Deletes the ticked redirects. */
    public function actionDeleteMany(): Response
    {
        $this->requirePostRequest();
        $ids = $this->request->getBodyParam('ids', []);
        $redirects = Plugin::getInstance()->getRedirects();
        $count = 0;
        foreach (is_array($ids) ? $ids : [$ids] as $id) {
            if (is_numeric($id) && $redirects->delete((int)$id)) {
                $count++;
            }
        }

        return $this->asSuccess(Craft::t('livehand-seo', '{count, plural, =1{1 redirect} other{# redirects}} deleted.', ['count' => $count]));
    }

    /**
     * The form's "Test an address" box: what the redirect being edited would
     * do at an address, before it's saved. Only this redirect is tried,
     * not the others it might lead to.
     */
    public function actionTest(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $matchType = MatchType::tryFrom(Input::text($this->request->getBodyParam('matchType', ''))) ?? MatchType::Exact;
        $source = trim(Input::text($this->request->getBodyParam('source', '')));
        $destination = trim(Input::text($this->request->getBodyParam('destination', '')));
        $statusCode = (int)$this->request->getBodyParam('statusCode', 301);
        $address = mb_substr(Input::text($this->request->getBodyParam('address', '')), 0, RedirectPath::MAX_LENGTH);
        if ($statusCode === 410) {
            $destination = '';
        }

        $error = $matchType === MatchType::Exact ? RedirectPath::sourceError($source) : RedirectPattern::sourceError($source, $matchType);
        if ($error === null && $statusCode !== 410) {
            $error = $matchType === MatchType::Exact
                ? RedirectPath::destinationError($destination)
                : ($destination === '' ? 'Enter where visitors should go.' : RedirectPattern::destinationError($destination, $source, $matchType));
        }
        if ($error !== null) {
            return $this->asJson(['error' => Craft::t('livehand-seo', $error)]);
        }

        if ($matchType === MatchType::Exact) {
            $matched = RedirectPath::normalize($address) === RedirectPath::normalize($source)
                ? new Redirect(null, null, $source, $destination !== '' ? $destination : null, in_array($statusCode, Redirect::STATUS_CODES, true) ? $statusCode : 301)
                : null;
        } else {
            $matched = (new PatternMatcher([new Redirect(null, null, $source, $destination !== '' ? $destination : null, in_array($statusCode, Redirect::STATUS_CODES, true) ? $statusCode : 301, $matchType)]))->find($address, null);
        }
        if ($matched === null) {
            return $this->asJson(['matches' => false, 'message' => Craft::t('livehand-seo', 'Doesn’t match: this redirect isn’t used for /{address}.', ['address' => RedirectPath::normalize($address)])]);
        }
        if ($matched->isGone()) {
            return $this->asJson(['matches' => true, 'message' => Craft::t('livehand-seo', 'Matches: answered with 410 Gone.')]);
        }
        $to = (string)$matched->destination;
        $to = RedirectPath::isAbsolute($to) ? $to : '/' . ltrim($to, '/');

        return $this->asJson(['matches' => true, 'destination' => $to, 'message' => Craft::t('livehand-seo', 'Matches: leads to {destination}', ['destination' => $to])]);
    }

    /** Applies the one-click fix for one redirect's issue (checked again first). */
    public function actionFix(): ?Response
    {
        $this->requirePostRequest();
        $checks = $this->requireChecks();
        $id = (int)$this->request->getRequiredBodyParam('id');
        $code = Input::text($this->request->getRequiredBodyParam('code'));
        if (!$checks->fix($id, $code)) {
            return $this->asFailure(Craft::t('livehand-seo', 'Couldn’t fix the redirect. It may have changed; check it again.'));
        }

        return $this->asSuccess(Craft::t('livehand-seo', 'Redirect fixed.'));
    }

    /** Applies the fix to every redirect with an issue (only issues whose fix is safe in bulk). */
    public function actionFixAll(): ?Response
    {
        $this->requirePostRequest();
        $checks = $this->requireChecks();
        $code = Input::text($this->request->getRequiredBodyParam('code'));
        if (!in_array($code, RedirectChecks::FIX_ALL_CODES, true)) {
            throw new BadRequestHttpException('This issue can’t be fixed in bulk.');
        }
        $count = $checks->fixAll($code);

        return $this->asSuccess(Craft::t('livehand-seo', '{count, plural, =1{1 redirect} other{# redirects}} fixed.', ['count' => $count]));
    }

    /** Checks every redirect again now, instead of waiting for the cached report to expire. */
    public function actionRecheck(): ?Response
    {
        $this->requirePostRequest();
        $this->requireChecks()->report(true);

        return $this->asSuccess(Craft::t('livehand-seo', 'Redirects checked.'));
    }

    /** Where to import from: Retour, config/redirects.php, or a CSV file. */
    public function actionImport(): Response
    {
        $imports = Plugin::getInstance()->getRedirectImports();

        return $this->asCpScreen()
            ->title(Craft::t('livehand-seo', 'Import redirects'))
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_REDIRECTS)
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->addCrumb(Craft::t('livehand-seo', 'Redirects'), 'livehand/seo/redirects')
            ->contentTemplate('livehand-seo/redirects/_import', [
                'retourCount' => $imports->retourCount(),
                'retourActive' => $imports->retourActive(),
                'etherCount' => $imports->etherCount(),
                'etherActive' => $imports->etherActive(),
                'otherPlugins' => $imports->otherPlugins(),
                'configCount' => $imports->configCount(),
                'maxMegabytes' => RedirectCsv::MAX_BYTES / 1_000_000,
            ]);
    }

    /**
     * Shows what an import would do. CSV files are kept in Craft's temp
     * folder until the import runs, under a token stored in the session.
     */
    public function actionPreview(): Response
    {
        $this->requirePostRequest();
        $source = Input::text($this->request->getRequiredBodyParam('source'));
        $imports = Plugin::getInstance()->getRedirectImports();
        $token = null;
        $csv = null;
        if ($source === RedirectImports::SOURCE_CSV) {
            $file = UploadedFile::getInstanceByName('file');
            if ($file === null || $file->getHasError()) {
                return $this->importError(Craft::t('livehand-seo', 'Choose a CSV file to import.'));
            }
            if ($file->size > RedirectCsv::MAX_BYTES) {
                return $this->importError(Craft::t('livehand-seo', 'The file is too large.'));
            }
            $csv = (string)file_get_contents($file->tempName);
            if (!mb_check_encoding($csv, 'UTF-8')) {
                return $this->importError(Craft::t('livehand-seo', 'Save the file as UTF-8 CSV and try again.'));
            }
            $token = bin2hex(random_bytes(16));
            file_put_contents(self::tempPath($token), $csv);
            Craft::$app->getSession()->set(self::SESSION_KEY, $token);
        } elseif (!in_array($source, [RedirectImports::SOURCE_RETOUR, RedirectImports::SOURCE_CONFIG, RedirectImports::SOURCE_ETHER, ...RedirectImports::pluginSources()], true)) {
            throw new BadRequestHttpException('Unknown import source');
        }

        $plan = $imports->plan($imports->read($source, $csv));
        $count = count($plan->redirects);

        $response = $this->asCpScreen()
            ->title(Craft::t('livehand-seo', 'Import redirects'))
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_REDIRECTS)
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->addCrumb(Craft::t('livehand-seo', 'Redirects'), 'livehand/seo/redirects')
            ->addCrumb(Craft::t('livehand-seo', 'Import'), 'livehand/seo/redirects/import')
            // Back to the upload or source choice, beside the header's Import button.
            ->additionalButtonsHtml(Html::a(
                $token !== null ? Craft::t('livehand-seo', 'Choose another file') : Craft::t('app', 'Cancel'),
                UrlHelper::cpUrl('livehand/seo/redirects/import'),
                ['class' => 'btn'],
            ));
        if ($count > 0) {
            $response
                ->action('livehand-seo/redirects/run-import')
                // Cmd/Ctrl+S mustn't run an import by habit.
                ->formAttributes(['data' => ['saveshortcut' => false]])
                ->submitButtonLabel(Craft::t('livehand-seo', 'Import {count, plural, =1{1 redirect} other{# redirects}}', ['count' => $count]));
        }

        return $response
            ->contentTemplate('livehand-seo/redirects/_preview', [
                'source' => $source,
                'sourceLabel' => self::sourceLabel($source),
                'token' => $token,
                'plan' => $plan,
                'sample' => array_slice($plan->redirects, 0, 25),
                'skippedByReason' => $plan->skippedByReason(),
                'sites' => self::siteNames(),
            ]);
    }

    /** Saves the planned redirects (planned again, in case anything changed). */
    public function actionRunImport(): Response
    {
        $this->requirePostRequest();
        $source = Input::text($this->request->getRequiredBodyParam('source'));
        if (!in_array($source, [RedirectImports::SOURCE_CSV, RedirectImports::SOURCE_RETOUR, RedirectImports::SOURCE_CONFIG, RedirectImports::SOURCE_ETHER, ...RedirectImports::pluginSources()], true)) {
            throw new BadRequestHttpException('Unknown import source');
        }
        $imports = Plugin::getInstance()->getRedirectImports();
        $csv = null;
        if ($source === RedirectImports::SOURCE_CSV) {
            $token = Input::text($this->request->getRequiredBodyParam('token'));
            $session = Craft::$app->getSession();
            if (!preg_match('/^[a-f0-9]{32}$/', $token) || $session->get(self::SESSION_KEY) !== $token || !is_file(self::tempPath($token))) {
                return $this->importError(Craft::t('livehand-seo', 'The uploaded file has expired. Upload it again.'));
            }
            $csv = (string)file_get_contents(self::tempPath($token));
            @unlink(self::tempPath($token));
            $session->remove(self::SESSION_KEY);
        }

        $plan = $imports->plan($imports->read($source, $csv));
        $saved = $imports->save($plan);

        $this->setSuccessFlash(Craft::t('livehand-seo', 'Imported {count, plural, =1{1 redirect} other{# redirects}}; {skipped} skipped.', [
            'count' => $saved,
            'skipped' => count($plan->skipped),
        ]));

        return $this->redirect('livehand/seo/redirects');
    }

    /** Every redirect as CSV, in the format the importer reads. */
    public function actionExport(): Response
    {
        $csv = Plugin::getInstance()->getRedirectImports()->exportCsv();

        return $this->response->sendContentAsFile($csv, 'redirects-' . date('Y-m-d') . '.csv', ['mimeType' => 'text/csv']);
    }

    private const SESSION_KEY = 'livehandSeoRedirectImport';

    private static function tempPath(string $token): string
    {
        return Craft::$app->getPath()->getTempPath() . "/livehand-seo-redirects-{$token}.csv";
    }

    private function importError(string $message): Response
    {
        $this->setFailFlash($message);

        return $this->redirect('livehand/seo/redirects/import');
    }

    private static function sourceLabel(string $source): string
    {
        return match ($source) {
            RedirectImports::SOURCE_RETOUR => 'Retour',
            RedirectImports::SOURCE_CONFIG => 'config/redirects.php',
            RedirectImports::SOURCE_ETHER => 'SEO by Ether',
            default => RedirectImports::pluginName($source) ?? Craft::t('livehand-seo', 'CSV file'),
        };
    }

    /** @return array<string, string> site ID => name */
    private static function siteNames(): array
    {
        $names = [];
        foreach (Craft::$app->getSites()->getAllSites(true) as $site) {
            $names[(string)$site->id] = Craft::t('site', $site->getName());
        }

        return $names;
    }

    private function requireChecks(): RedirectChecks
    {
        $checks = Plugin::getInstance()->getRedirectChecks();
        if (!$checks->isChecking()) {
            throw new ForbiddenHttpException('Redirect checks aren’t included in this edition.');
        }

        return $checks;
    }

    /**
     * The summary above the list: each issue with its count, most serious first.
     *
     * @param array{checkedAt: int, checked: int, issues: array<int, list<array{code: string, severity: string, fix: string|null, fixDestination: string|null}>>} $report
     * @return array<string, mixed>
     */
    private function health(array $report): array
    {
        $severities = [];
        foreach ($report['issues'] as $issues) {
            foreach ($issues as $issue) {
                $severities[$issue['code']] = $issue['severity'];
            }
        }
        $items = [];
        foreach (RedirectChecks::counts($report) as $code => $count) {
            $severity = $severities[$code] ?? '';
            $items[] = [
                'code' => $code,
                'count' => $count,
                'severity' => $severity,
                'severityLabel' => RedirectChecks::severityLabel($severity),
                'label' => RedirectChecks::label($code),
                'description' => RedirectChecks::description($code),
                'canFixAll' => in_array($code, RedirectChecks::FIX_ALL_CODES, true),
                'fixAllQuestion' => RedirectChecks::fixAllQuestion($code, $count),
            ];
        }

        return [
            'items' => $items,
            'checked' => $report['checked'],
            'checkedAt' => (new \DateTime())->setTimestamp($report['checkedAt']),
            'withIssues' => count($report['issues']),
        ];
    }

    /**
     * What the list shows for a row.
     *
     * @param array<string, mixed> $row
     * @param array{issues: array<int, list<array{code: string, severity: string, fix: string|null, fixDestination: string|null}>>}|null $report
     * @return array<string, mixed>
     */
    private function present(array $row, ?array $report = null): array
    {
        $isAutomatic = Redirects::isAutomatic($row);
        $element = $this->element($row);
        $site = $row['siteId'] !== null ? Craft::$app->getSites()->getSiteById((int)$row['siteId']) : null;

        return [
            'id' => (int)$row['id'],
            // Patterns are shown as written; exact addresses with their leading slash.
            'source' => $row['matchType'] === MatchType::Exact->value ? '/' . $row['source'] : (string)$row['source'],
            'destination' => match (true) {
                (int)$row['statusCode'] === 410 => null,
                $isAutomatic => $element ? $element->getUrl() : null,
                // Site paths are stored without the slash; "" is the home page.
                RedirectPath::isAbsolute((string)$row['destination']) => (string)$row['destination'],
                default => '/' . $row['destination'],
            },
            'element' => $element,
            'automatic' => $isAutomatic,
            'matchType' => (string)$row['matchType'],
            'matchLabel' => self::matchOptions()[(string)$row['matchType']]['short'] ?? null,
            'priority' => (int)($row['priority'] ?? 0),
            'statusCode' => (int)$row['statusCode'],
            'statusLabel' => self::statusOptions()[(int)$row['statusCode']] ?? (string)$row['statusCode'],
            'site' => $site,
            'enabled' => (bool)$row['enabled'],
            'hitCount' => (int)$row['hitCount'],
            // Craft's config/redirects.php answers this address first, so ours is never used.
            'hiddenBy' => $row['matchType'] === MatchType::Exact->value ? self::hiddenBy((string)$row['source'], $site) : null,
            'lastHitAt' => Dates::local($row['lastHitAt']),
            'issues' => array_map(static fn(array $issue): array => $issue + [
                'label' => RedirectChecks::label($issue['code']),
                'severityLabel' => RedirectChecks::severityLabel($issue['severity']),
                'description' => RedirectChecks::description($issue['code']),
                'fixLabel' => RedirectChecks::fixLabel($issue),
            ], $report['issues'][(int)$row['id']] ?? []),
        ];
    }

    /**
     * The config/redirects.php rule that answers an exact address first, if
     * any: for one site, or for any site when the redirect is for all.
     */
    private static function hiddenBy(string $source, ?Site $site): ?string
    {
        foreach ($site !== null ? [$site] : Craft::$app->getSites()->getAllSites() as $candidate) {
            $rule = CraftRedirectRules::matchPath($source, $candidate);
            if ($rule !== null) {
                return $rule->from;
            }
        }

        return null;
    }

    /**
     * The page an automatic redirect leads to.
     *
     * @param array<string, mixed> $row
     * @return ElementInterface|false|null false if this person may not view it, null if it's gone
     */
    private function element(array $row): ElementInterface|false|null
    {
        if ($row['elementId'] === null) {
            return null;
        }
        $elements = Craft::$app->getElements();
        $element = $elements->getElementById((int)$row['elementId'], null, $row['siteId'] !== null ? (int)$row['siteId'] : null);
        $user = Craft::$app->getUser()->getIdentity();

        return $element === null || ($user !== null && $elements->canView($element, $user)) ? $element : false;
    }

    /** @return list<array{label: string, value: string}> */
    private function siteOptions(): array
    {
        $options = [['label' => Craft::t('livehand-seo', 'All sites'), 'value' => '']];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $options[] = ['label' => Craft::t('site', $site->getName()), 'value' => (string)$site->id];
        }

        return $options;
    }

    /** @return array<string, array{label: string, short: string|null}> */
    public static function matchOptions(): array
    {
        return [
            MatchType::Exact->value => ['label' => Craft::t('livehand-seo', 'Exact address'), 'short' => null],
            MatchType::Wildcard->value => ['label' => Craft::t('livehand-seo', 'Wildcard (*)'), 'short' => Craft::t('livehand-seo', 'Wildcard')],
            MatchType::Regex->value => ['label' => Craft::t('livehand-seo', 'Regular expression'), 'short' => Craft::t('livehand-seo', 'Regex')],
        ];
    }

    /** @return array<int, string> */
    public static function statusOptions(): array
    {
        return [
            301 => Craft::t('livehand-seo', '301 Moved permanently'),
            302 => Craft::t('livehand-seo', '302 Found (temporary)'),
            307 => Craft::t('livehand-seo', '307 Temporary redirect'),
            308 => Craft::t('livehand-seo', '308 Permanent redirect'),
            410 => Craft::t('livehand-seo', '410 Gone (removed for good)'),
        ];
    }
}
