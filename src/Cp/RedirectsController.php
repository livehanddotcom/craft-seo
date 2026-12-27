<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Feature;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Url;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Plugin;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Elements;
use LiveHand\Seo\Redirects\Redirects;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use LiveHand\Seo\Engine\Import\RedirectCsv;
use LiveHand\Seo\Engine\Redirect\MatchType;
use LiveHand\Seo\Engine\Redirect\PatternMatcher;
use LiveHand\Seo\Engine\Redirect\Redirect;
use LiveHand\Seo\Engine\Redirect\RedirectPath;
use LiveHand\Seo\Engine\Redirect\RedirectPattern;
use LiveHand\Seo\Redirects\RedirectChecks;

final class RedirectsController extends Screen
{
    private const PER_PAGE = 50;

    public function index()
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        $sites = app(\CraftCms\Cms\Site\Sites::class);
        // Not "site": Craft adds that to every CP URL, which would make
        // "All sites" impossible to link to.
        $siteHandle = Input::text(request()->query('forSite', ''));
        $site = $siteHandle !== '' ? $sites->getSiteByHandle($siteHandle) : null;
        $search = Input::text(request()->query('search', ''));
        // ?element=ID: only the redirects that lead to that page (from its sidebar).
        $elementId = request()->query('element');
        $leadingTo = is_numeric($elementId)
            ? app(Elements::class)->getElementById((int)$elementId, null, $site->id ?? $sites->getPrimarySite()->id)
            : null;
        $user = \CraftCms\Cms\currentUserElement();
        if ($leadingTo !== null && (!$leadingTo->getUrl() || $user === null || !$leadingTo->canView($user))) {
            $leadingTo = null;
        }

        // Health checks: the cached report, and ?issue=CODE to list only those redirects.
        $checks = app(RedirectChecks::class);
        $report = $checks->isChecking() ? $checks->report() : null;
        $issue = Input::text(request()->query('issue', ''));
        $issue = $report !== null && in_array($issue, RedirectChecks::CODES, true) ? $issue : null;
        $ids = $issue !== null ? RedirectChecks::idsWith($report, $issue) : null;

        $total = app(Redirects::class)->list($site?->id, $search, 1, 0, $leadingTo, $ids)['total'];
        $pageCount = max(1, (int)ceil($total / self::PER_PAGE));
        $page = min($pageCount, max(1, (int)request()->query('page', '1')));
        $rows = app(Redirects::class)->list($site?->id, $search, self::PER_PAGE, ($page - 1) * self::PER_PAGE, $leadingTo, $ids)['rows'];
        $pages = $this->pages($rows);

        return $this->screen('redirects', Text::t('Redirects'), SiteMenu::crumb($sites->getAllSites()->all(), $site, ['allSites' => true]))
            ->contentTemplate('livehand-seo/redirects/_index', [
            'rows' => array_map(fn(array $row): array => $this->present($row, $pages[$row['id']] ?? null, $report), $rows),
            'health' => $report !== null ? $this->health($report) : null,
            'issue' => $issue,
            'issueLabel' => $issue !== null ? RedirectChecks::label($issue) : null,
            'total' => $total,
            'page' => $page,
            'pageCount' => $pageCount,
            'search' => $search,
            'site' => $site,
            'sites' => $sites->getAllSites()->all(),
            'canChangeSettings' => $user?->isAdmin() && app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges,
            'serving' => Plugin::settings()->redirectsEnabled,
            'retourActive' => app(RedirectImports::class)->retourActive(),
            'etherActive' => app(\LiveHand\Seo\Import\EtherImport::class)->etherActive(),
            'otherActive' => app(RedirectImports::class)->activePluginNames(),
            'automatic' => Plugin::settings()->autoRedirects,
            'canImport' => Feature::Importers->enabled(),
            'leadingTo' => $leadingTo,
            // Craft's own rules, listed read-only (they win over ours).
            'craftRules' => CraftRedirectRules::forDisplay(),
        ]);
    }

    /**
     * @param array<string, mixed>|null $values posted values after a failed save
     * @param array<string, string>|null $errors
     */
    public function edit(?int $redirectId = null, ?array $values = null, ?array $errors = null)
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        $row = null;
        if ($redirectId !== null) {
            $row = app(Redirects::class)->getRow($redirectId) ?? throw new NotFoundHttpException('Redirect not found');
        }
        $automatic = $row !== null && $row['elementId'] !== null;
        $element = $automatic ? $this->pages([$row])[$row['id']] ?? null : null;
        if ($values === null) {
            $values = $row ?? $this->prefill();
            if ($element !== null) {
                // Where the page is now, unless this person may not know.
                $uri = $element ? (string)$element->uri : '';
                $values['destination'] = $uri === Element::HOMEPAGE_URI ? '' : $uri;
            }
        }
        [$from] = $this->returnTo();

        // Everything is in the form itself: in a narrow window, Craft lays a side panel over it.
        return (new ScreenResponse())
            ->title($row === null ? Text::t('New redirect') : Text::t('Edit redirect'))
            ->selectedSubnavItem('seo-redirects')
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->addCrumb(Text::t('Redirects'), 'livehand/seo/redirects')
            ->contentTemplate('livehand-seo/redirects/_edit', [
                'redirectId' => $redirectId,
                'from' => $from,
                'back' => $from === '404s' && is_array(request()->input('back')) ? request()->input('back') : [],
                'values' => $values,
                'errors' => $errors ?? [],
                'automatic' => $automatic,
                'element' => $element,
                'siteOptions' => $this->siteOptions(),
                'statusOptions' => self::statusOptions(),
                'canPatterns' => Feature::PatternRedirects->enabled(),
                'matchOptions' => self::matchOptions(),
            ]);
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
        $from = (string)request()->input('from', '');
        if ($from === '404s') {
            // Back to the same site, view, sort and page of the log.
            $back = request()->input('back');
            $params = [];
            if (is_array($back)) {
                if (is_string($back['forSite'] ?? null) && app(\CraftCms\Cms\Site\Sites::class)->getSiteByHandle($back['forSite']) !== null) {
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

            return [$from, Url::cpUrl('livehand/seo/404s', $params)];
        }
        if (preg_match('/^element:(\d+)$/', $from, $m)) {
            $siteId = request()->input('siteId');
            $element = app(Elements::class)->getElementById((int)$m[1], null, is_numeric($siteId) ? (int)$siteId : null);
            $user = \CraftCms\Cms\currentUserElement();
            $url = $element !== null && $user !== null && $element->canView($user) ? $element->getCpEditUrl() : null;
            if ($url !== null && Gate::allows(Plugin::PERMISSION_REDIRECTS)) {
                return [$from, $url];
            }
        }

        return [null, Url::cpUrl('livehand/seo/redirects')];
    }

    /**
     * A new redirect's values, prefilled from the query string (the 404 log
     * links here with the missing address, its site and a suggested page).
     *
     * @return array<string, mixed>
     */
    private function prefill(): array
    {
        $siteId = request()->query('siteId');
        $siteId = is_numeric($siteId) && app(\CraftCms\Cms\Site\Sites::class)->getSiteById((int)$siteId) !== null ? (int)$siteId : null;

        return [
            'statusCode' => 301,
            'siteId' => $siteId,
            'enabled' => true,
            'matchType' => MatchType::Exact->value,
            'priority' => 0,
            'source' => mb_substr(Input::text(request()->query('source', '')), 0, RedirectPath::MAX_LENGTH),
            'destination' => mb_substr(Input::text(request()->query('destination', '')), 0, RedirectPath::MAX_LENGTH),
        ];
    }

    public function save()
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        $id = request()->input('redirectId');
        $siteId = request()->input('siteId');
        $values = [
            'id' => $id !== null && $id !== '' ? (int)$id : null,
            'siteId' => $siteId !== null && $siteId !== '' ? (int)$siteId : null,
            'source' => Input::text(request()->input('source', '')),
            'destination' => Input::text(request()->input('destination', '')),
            'statusCode' => (int)request()->input('statusCode', 301),
            'enabled' => (bool)request()->input('enabled', true),
            'matchType' => Input::text(request()->input('matchType', MatchType::Exact->value)),
            'priority' => (int)request()->input('priority', 0),
        ];
        if ($values['siteId'] !== null && app(\CraftCms\Cms\Site\Sites::class)->getSiteById($values['siteId']) === null) {
            $values['siteId'] = null;
        }
        if ($values['id'] !== null && app(Redirects::class)->getRow($values['id']) === null) {
            throw new NotFoundHttpException('Redirect not found');
        }

        $errors = app(Redirects::class)->saveManual($values);
        if ($errors !== []) {
            if (request()->expectsJson()) {
                return $this->asFailure(Text::t('Couldn’t save the redirect.'), ['errors' => $errors]);
            }

            return $this->edit($values['id'], $values, $errors);
        }
        if (request()->expectsJson()) {
            return $this->asSuccess(Text::t('Redirect saved.'));
        }

        return redirect($this->returnTo()[1])->with('success', Text::t('Redirect saved.'));
    }

    public function delete()
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        $id = (int)$this->required('id');
        if (!app(Redirects::class)->delete($id)) {
            throw new NotFoundHttpException('Redirect not found');
        }

        return $this->asSuccess(Text::t('Redirect deleted.'));
    }

    /** Deletes the ticked redirects. */
    public function deleteMany()
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        $ids = request()->input('ids', []);
        $redirects = app(Redirects::class);
        $count = 0;
        foreach (is_array($ids) ? $ids : [$ids] as $id) {
            if (is_numeric($id) && $redirects->delete((int)$id)) {
                $count++;
            }
        }

        return $this->asSuccess(Text::t('{count, plural, =1{1 redirect} other{# redirects}} deleted.', ['count' => $count]));
    }

    /**
     * The form's "Test an address" box: what the redirect being edited would
     * do at an address, before it's saved. Only this redirect is tried,
     * not the others it might lead to.
     */
    public function test()
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        abort_unless(request()->expectsJson(), 400);
        $matchType = MatchType::tryFrom(Input::text(request()->input('matchType', ''))) ?? MatchType::Exact;
        $source = trim(Input::text(request()->input('source', '')));
        $destination = trim(Input::text(request()->input('destination', '')));
        $statusCode = (int)request()->input('statusCode', 301);
        $address = mb_substr(Input::text(request()->input('address', '')), 0, RedirectPath::MAX_LENGTH);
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
            return response()->json(['error' => Text::t($error)]);
        }

        if ($matchType === MatchType::Exact) {
            $matched = RedirectPath::normalize($address) === RedirectPath::normalize($source)
                ? new Redirect(null, null, $source, $destination !== '' ? $destination : null, in_array($statusCode, Redirect::STATUS_CODES, true) ? $statusCode : 301)
                : null;
        } else {
            $matched = (new PatternMatcher([new Redirect(null, null, $source, $destination !== '' ? $destination : null, in_array($statusCode, Redirect::STATUS_CODES, true) ? $statusCode : 301, $matchType)]))->find($address, null);
        }
        if ($matched === null) {
            return response()->json(['matches' => false, 'message' => Text::t('Doesn’t match: this redirect isn’t used for /{address}.', ['address' => RedirectPath::normalize($address)])]);
        }
        if ($matched->isGone()) {
            return response()->json(['matches' => true, 'message' => Text::t('Matches: answered with 410 Gone.')]);
        }
        $to = (string)$matched->destination;
        $to = RedirectPath::isAbsolute($to) ? $to : '/' . ltrim($to, '/');

        return response()->json(['matches' => true, 'destination' => $to, 'message' => Text::t('Matches: leads to {destination}', ['destination' => $to])]);
    }

    /** Applies the one-click fix for one redirect's issue (checked again first). */
    public function fix()
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        $checks = $this->requireChecks();
        $id = (int)$this->required('id');
        $code = Input::text($this->required('code'));
        if (!$checks->fix($id, $code)) {
            return $this->asFailure(Text::t('Couldn’t fix the redirect. It may have changed; check it again.'));
        }

        return $this->asSuccess(Text::t('Redirect fixed.'));
    }

    /** Applies the fix to every redirect with an issue (only issues whose fix is safe in bulk). */
    public function fixAll()
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        $checks = $this->requireChecks();
        $code = Input::text($this->required('code'));
        if (!in_array($code, RedirectChecks::FIX_ALL_CODES, true)) {
            throw new BadRequestHttpException('This issue can’t be fixed in bulk.');
        }
        $count = $checks->fixAll($code);

        return $this->asSuccess(Text::t('{count, plural, =1{1 redirect} other{# redirects}} fixed.', ['count' => $count]));
    }

    /** Checks every redirect again now, instead of waiting for the cached report to expire. */
    public function recheck()
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        $this->requireChecks()->report(true);

        return $this->asSuccess(Text::t('Redirects checked.'));
    }

    /** Choose a redirects CSV file. */
    public function import()
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        return (new ScreenResponse())
            ->title(Text::t('Import redirects'))
            ->selectedSubnavItem('seo-redirects')
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->addCrumb(Text::t('Redirects'), 'livehand/seo/redirects')
            ->contentTemplate('livehand-seo/redirects/_import', [
                'sources' => RedirectImports::named(),
                'imports' => app(RedirectImports::class),
                'maxMegabytes' => RedirectCsv::MAX_BYTES / 1_000_000,
            ]);
    }

    /**
     * Shows what an import would do. CSV files are kept in Craft's temp
     * folder until the import runs, under a token stored in the session.
     */
    public function preview()
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        $source = Input::text($this->required('source'));
        $imports = app(RedirectImports::class);
        if ($source === RedirectImports::SOURCE_CSV) {
            $file = request()->file('file');
            if ($file === null || !$file instanceof \Illuminate\Http\UploadedFile || !$file->isValid()) {
                return $this->importError(Text::t('Choose a CSV file to import.'));
            }
            if ($file->getSize() > RedirectCsv::MAX_BYTES) {
                return $this->importError(Text::t('The file is too large.'));
            }
            $csv = (string)file_get_contents($file->getRealPath());
            if (!mb_check_encoding($csv, 'UTF-8')) {
                return $this->importError(Text::t('Save the file as UTF-8 CSV and try again.'));
            }
            $token = bin2hex(random_bytes(16));
            abort_if(file_put_contents(self::tempPath($token), $csv) === false, 500);
            chmod(self::tempPath($token), 0600);
            session()->put(self::SESSION_KEY, $token);
        } elseif (isset(RedirectImports::named()[$source])) {
            $csv = $token = null;
        } else {
            throw new BadRequestHttpException('Unknown import source');
        }

        $plan = $imports->plan($imports->read($source, $csv));

        return (new ScreenResponse())
            ->title(Text::t('Import redirects'))
            ->selectedSubnavItem('seo-redirects')
            ->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL)
            ->addCrumb(Text::t('Redirects'), 'livehand/seo/redirects')
            ->addCrumb(Text::t('Import'), 'livehand/seo/redirects/import')
            ->contentTemplate('livehand-seo/redirects/_preview', [
                'source' => $source,
                'sourceLabel' => RedirectImports::named()[$source] ?? Text::t('CSV file'),
                'token' => $token,
                'plan' => $plan,
                'sample' => array_slice($plan->redirects, 0, 25),
                'skippedByReason' => $plan->skippedByReason(),
                'sites' => self::siteNames(),
            ]);
    }

    /** Saves the planned redirects (planned again, in case anything changed). */
    public function runImport()
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        $source = Input::text($this->required('source'));
        if ($source !== RedirectImports::SOURCE_CSV && !isset(RedirectImports::named()[$source])) {
            throw new BadRequestHttpException('Unknown import source');
        }
        $imports = app(RedirectImports::class);
        $csv = null;
        if ($source === RedirectImports::SOURCE_CSV) {
            $token = Input::text($this->required('token'));
            $session = session();
            if (!preg_match('/^[a-f0-9]{32}$/', $token) || $session->get(self::SESSION_KEY) !== $token || !is_file(self::tempPath($token))) {
                return $this->importError(Text::t('The uploaded file has expired. Upload it again.'));
            }
            $csv = (string)file_get_contents(self::tempPath($token));
            @unlink(self::tempPath($token));
            $session->forget(self::SESSION_KEY);
        }
        $plan = $imports->plan($imports->read($source, $csv));
        $saved = $imports->save($plan);

        $this->setSuccessFlash(Text::t('Imported {count, plural, =1{1 redirect} other{# redirects}}; {skipped} skipped.', [
            'count' => $saved,
            'skipped' => count($plan->skipped),
        ]));

        return $this->redirect('livehand/seo/redirects');
    }

    /** Every redirect as CSV, in the format the importer reads. */
    public function export()
    {
        Gate::authorize(Plugin::PERMISSION_REDIRECTS);
        $csv = app(RedirectImports::class)->exportCsv();

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="redirects-'.date('Y-m-d').'.csv"',
        ]);
    }

    private const SESSION_KEY = 'livehandSeoRedirectImport';

    private static function tempPath(string $token): string
    {
        return sys_get_temp_dir() . "/livehand-seo-redirects-{$token}.csv";
    }

    private function importError(string $message)
    {
        $this->setFailFlash($message);

        return $this->redirect('livehand/seo/redirects/import');
    }

    /** @return array<string, string> site ID => name */
    private static function siteNames(): array
    {
        $names = [];
        foreach (app(\CraftCms\Cms\Site\Sites::class)->getAllSites(true) as $site) {
            $names[(string)$site->id] = Text::name($site->getName());
        }

        return $names;
    }

    private function requireChecks(): RedirectChecks
    {
        $checks = app(RedirectChecks::class);
        if (!$checks->isChecking()) {
            throw new AccessDeniedHttpException('Redirect checks aren’t included in this edition.');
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
     * @param ElementInterface|false|null $element Of an automatic redirect: false if this person may not view it, null if it's gone
     * @param array{issues: array<int, list<array{code: string, severity: string, fix: string|null, fixDestination: string|null}>>}|null $report
     * @return array<string, mixed>
     */
    private function present(array $row, ElementInterface|false|null $element, ?array $report = null): array
    {
        $site = $row['siteId'] !== null ? app(\CraftCms\Cms\Site\Sites::class)->getSiteById((int)$row['siteId']) : null;

        return [
            'id' => (int)$row['id'],
            // Patterns are shown as written; exact addresses with their leading slash.
            'source' => $row['matchType'] === MatchType::Exact->value ? '/' . $row['source'] : (string)$row['source'],
            'destination' => match (true) {
                (int)$row['statusCode'] === 410 => null,
                $row['elementId'] !== null => $element ? $element->getUrl() : null,
                // Site paths are stored without the slash; "" is the home page.
                RedirectPath::isAbsolute((string)$row['destination']) => (string)$row['destination'],
                default => '/' . $row['destination'],
            },
            'element' => $element,
            'automatic' => $row['elementId'] !== null,
            'matchType' => (string)$row['matchType'],
            'matchLabel' => self::matchOptions()[(string)$row['matchType']]['short'] ?? null,
            'priority' => (int)($row['priority'] ?? 0),
            'statusCode' => (int)$row['statusCode'],
            'statusLabel' => self::statusOptions()[(int)$row['statusCode']] ?? (string)$row['statusCode'],
            'site' => $site,
            'enabled' => (bool)$row['enabled'],
            'hitCount' => (int)$row['hitCount'],
            // Craft's config/craft/redirects.php answers this address first, so ours is never used.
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
     * The config/craft/redirects.php rule that answers an exact address first, if
     * any: for one site, or for any site when the redirect is for all.
     */
    private static function hiddenBy(string $source, ?Site $site): ?string
    {
        foreach ($site !== null ? [$site] : app(\CraftCms\Cms\Site\Sites::class)->getAllSites() as $candidate) {
            $rule = CraftRedirectRules::matchPath($source, $candidate);
            if ($rule !== null) {
                return $rule->from;
            }
        }

        return null;
    }

    /**
     * Where automatic redirects lead.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, ElementInterface|false|null> By redirect ID: false if this person may not view it, null if it's gone
     */
    private function pages(array $rows): array
    {
        $primary = (int)app(\CraftCms\Cms\Site\Sites::class)->getPrimarySite()->id;
        $wanted = [];
        foreach ($rows as $row) {
            if ($row['elementId'] !== null) {
                $wanted[(int)$row['id']] = ['elementId' => (int)$row['elementId'], 'siteId' => (int)($row['siteId'] ?? $primary)];
            }
        }
        $elements = $this->elements(array_values($wanted));

        return array_map(static fn (array $page) => $elements["{$page['elementId']}:{$page['siteId']}"] ?? null, $wanted);
    }

    /** @return list<array{label: string, value: string}> */
    private function siteOptions(): array
    {
        $options = [['label' => Text::t('All sites'), 'value' => '']];
        foreach (app(\CraftCms\Cms\Site\Sites::class)->getAllSites() as $site) {
            $options[] = ['label' => Text::name($site->getName()), 'value' => (string)$site->id];
        }

        return $options;
    }

    /** @return array<string, array{label: string, short: string|null}> */
    public static function matchOptions(): array
    {
        return [
            MatchType::Exact->value => ['label' => Text::t('Exact address'), 'short' => null],
            MatchType::Wildcard->value => ['label' => Text::t('Wildcard (*)'), 'short' => Text::t('Wildcard')],
            MatchType::Regex->value => ['label' => Text::t('Regular expression'), 'short' => Text::t('Regex')],
        ];
    }

    /** @return array<int, string> */
    public static function statusOptions(): array
    {
        return [
            301 => Text::t('301 Moved permanently'),
            302 => Text::t('302 Found (temporary)'),
            307 => Text::t('307 Temporary redirect'),
            308 => Text::t('308 Permanent redirect'),
            410 => Text::t('410 Gone (removed for good)'),
        ];
    }
}
