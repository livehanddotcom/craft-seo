<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Plugin;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use CraftCms\Cms\User\Elements\User;
use LiveHand\Seo\Engine\Bulk\SeoValuesCsv;

final class BulkController extends Screen
{
    private const SESSION_KEY = 'livehandSeoBulkImport';

    private function renderTemplate(string $view, array $data): CpScreenResponse
    {
        $site = $data['site'];
        $title = Text::t('Bulk SEO editor');
        $sites = app(Sites::class);
        if ($view === 'livehand-seo/bulk/_index') {
            $screen = $this->screen('bulk', $title, SiteMenu::crumb($sites->getEditableSites()->all(), $site, ['param' => 'site']));
        } else {
            $screen = $this->screen('bulk', $sites->isMultiSite()
                ? Text::t('Import SEO titles and descriptions into {site}', ['site' => Text::name($site->getName())])
                : Text::t('Import SEO titles and descriptions'))
                ->addCrumb($title, 'livehand/seo/bulk?site='.$site->handle);
        }

        return $screen->contentTemplate($view, $data);
    }

    public function index()
    {
        Gate::authorize(Plugin::PERMISSION_BULK);
        $site = $this->requestedSite() ?? throw new AccessDeniedHttpException('You can’t edit any site.');
        $editor = app(BulkEditor::class);
        $filters = $this->filters();
        $page = max(1, (int)request()->query('page', '1'));
        $result = $editor->page($site, $filters, $page, $this->user());
        $pageCount = max(1, (int)ceil($result['total'] / BulkEditor::PAGE_SIZE));
        if ($page > $pageCount) {
            $page = $pageCount;
            $result = $editor->page($site, $filters, $page, $this->user());
        }

        return $this->renderTemplate('livehand-seo/bulk/_index', [
            'site' => $site,
            'filters' => $filters,
            'sources' => $editor->sources($site),
            'issues' => array_combine(BulkEditor::ISSUES, array_map(
                static fn(string $id): string => FindingText::label($id),
                BulkEditor::ISSUES,
            )),
            'rows' => $result['rows'],
            'total' => $result['total'],
            'hidden' => $result['hidden'],
            'page' => $page,
            'pageCount' => $pageCount,
            'perPage' => BulkEditor::PAGE_SIZE,
            'maxLength' => BulkEditor::MAX_LENGTH,
        ]);
    }

    /** Saves the rows that changed in the grid. */
    public function save()
    {
        Gate::authorize(Plugin::PERMISSION_BULK);
        $site = $this->postedSite();
        $changes = [];
        foreach ((array)request()->input('rows', []) as $id => $values) {
            if (!ctype_digit((string)$id) || !is_array($values)) {
                continue;
            }
            $change = array_intersect_key($values, ['title' => true, 'description' => true]);
            if ($change !== []) {
                $changes[(int)$id] = array_map(Input::text(...), $change);
            }
        }

        return $this->respond(app(BulkEditor::class)->save($site, $changes, $this->user()));
    }

    /** "Use the defaults": clears the SEO title and description of the chosen pages. */
    public function clear()
    {
        Gate::authorize(Plugin::PERMISSION_BULK);
        $site = $this->postedSite();
        $ids = array_filter(array_map('intval', (array)request()->input('ids', [])));
        $changes = array_fill_keys($ids, ['title' => '', 'description' => '']);

        return $this->respond(app(BulkEditor::class)->save($site, $changes, $this->user()));
    }

    /** Every page that matches the filters, as CSV. */
    public function export()
    {
        Gate::authorize(Plugin::PERMISSION_BULK);
        $site = $this->requestedSite() ?? throw new AccessDeniedHttpException('You can’t edit any site.');
        $csv = app(BulkEditor::class)->exportCsv($site, $this->filters(), $this->user());

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="seo-'.$site->handle.'-'.date('Y-m-d').'.csv"',
        ]);
    }

    /** The upload form. */
    public function import()
    {
        Gate::authorize(Plugin::PERMISSION_BULK);
        $site = $this->requestedSite() ?? throw new AccessDeniedHttpException('You can’t edit any site.');

        return $this->renderTemplate('livehand-seo/bulk/_import', [
            'site' => $site,
            'plan' => null,
            'maxMegabytes' => SeoValuesCsv::MAX_BYTES / 1_000_000,
        ]);
    }

    /**
     * What an uploaded file would change. The file waits in Craft's temp
     * folder, under a token kept in the session, until it's imported.
     */
    public function previewImport()
    {
        Gate::authorize(Plugin::PERMISSION_BULK);
        $site = $this->postedSite();
        $file = request()->file('file');
        $error = match (true) {
            $file === null || !$file instanceof \Illuminate\Http\UploadedFile || !$file->isValid() => Text::t('Choose a CSV file to import.'),
            $file->getSize() > SeoValuesCsv::MAX_BYTES => Text::t('The file is too large.'),
            default => null,
        };
        $csv = $error === null ? (string)file_get_contents((string)$file->getRealPath()) : '';
        if ($error === null && !mb_check_encoding($csv, 'UTF-8')) {
            $error = Text::t('Save the file as UTF-8 CSV and try again.');
        }
        if ($error !== null) {
            $this->setFailFlash($error);

            return $this->redirect('livehand/seo/bulk/import?site=' . $site->handle);
        }

        $token = bin2hex(random_bytes(16));
        abort_if(file_put_contents(self::tempPath($token), $csv) === false, 500);
        chmod(self::tempPath($token), 0600);
        session()->put(self::SESSION_KEY, $token);

        $plan = app(BulkEditor::class)->planImport($site, $csv, $this->user());
        // Skipped rows by reason, the first 20 of each listed (see _skipped):
        // grouped here, as a whole file of them would be slow in Twig.
        $skippedGroups = [];
        foreach ($plan['skipped'] as $skip) {
            $group = &$skippedGroups[$skip['message']];
            $group ??= [];
            $group[] = ['label' => $skip['line'] ? Text::t('line {line}', ['line' => $skip['line']]) : '–'];
            unset($group);
        }

        return $this->renderTemplate('livehand-seo/bulk/_import', [
            'site' => $site,
            'plan' => $plan,
            'skippedGroups' => $skippedGroups,
            'token' => $token,
            'maxMegabytes' => SeoValuesCsv::MAX_BYTES / 1_000_000,
        ]);
    }

    /** Imports the uploaded file, planned again in case anything changed since the preview. */
    public function runImport()
    {
        Gate::authorize(Plugin::PERMISSION_BULK);
        $site = $this->postedSite();
        $token = Input::text($this->required('token'));
        $session = session();
        if (!preg_match('/^[a-f0-9]{32}$/', $token) || $session->get(self::SESSION_KEY) !== $token || !is_file(self::tempPath($token))) {
            $this->setFailFlash(Text::t('The uploaded file has expired. Upload it again.'));

            return $this->redirect('livehand/seo/bulk/import?site=' . $site->handle);
        }
        $csv = (string)file_get_contents(self::tempPath($token));
        @unlink(self::tempPath($token));
        $session->forget(self::SESSION_KEY);

        $editor = app(BulkEditor::class);
        $user = $this->user() ?? throw new AccessDeniedHttpException();
        $plan = $editor->planImport($site, $csv, $user);
        $result = $editor->applyImport($site, $plan['changes'], $user);
        if ($result === null) {
            $this->setSuccessFlash(Text::t('Saving {count} pages in the background.', ['count' => count($plan['changes'])]));
        } elseif ($result['errors'] !== []) {
            $this->setFailFlash(Text::t('Saved {saved, plural, =1{1 page} other{# pages}}; {failed, plural, =1{1 couldn’t be saved} other{# couldn’t be saved}}: {first}', [
                'saved' => $result['saved'],
                'failed' => count($result['errors']),
                'first' => reset($result['errors']),
            ]));
        } else {
            $this->setSuccessFlash(Text::t('Saved {count, plural, =1{1 page} other{# pages}}.', ['count' => $result['saved']]));
        }

        return $this->redirect('livehand/seo/bulk?site=' . $site->handle);
    }

    // Helpers ------------------------------------------------------------------

    /** @return array{source: string|null, issue: string|null, search: string|null} */
    private function filters(): array
    {
        $param = fn(string $name): ?string => ($value = trim(Input::text(request()->input($name, '')))) !== '' ? $value : null;
        $issue = $param('issue');

        return [
            'source' => $param('source'),
            'issue' => $issue !== null && ($issue === BulkEditor::ANY_ISSUE || in_array($issue, BulkEditor::ISSUES, true)) ? $issue : null,
            'search' => $param('search'),
        ];
    }

    /** The posted site, which the user must be able to edit. */
    private function postedSite(): Site
    {
        $site = app(\CraftCms\Cms\Site\Sites::class)->getSiteById((int)$this->required('siteId'))
            ?? throw new BadRequestHttpException('Unknown site');
        if (app(\CraftCms\Cms\Site\Sites::class)->isMultiSite() && !$this->user()?->can('editSite:' . $site->uid)) {
            throw new AccessDeniedHttpException('You can’t edit this site.');
        }

        return $site;
    }

    private function user(): ?User
    {
        $user = \CraftCms\Cms\currentUserElement();

        return $user instanceof User ? $user : null;
    }

    /** @param array{saved: int, unchanged: int, errors: array<int, string>} $result */
    private function respond(array $result)
    {
        $data = ['saved' => $result['saved'], 'unchanged' => $result['unchanged'], 'errors' => $result['errors']];
        if ($result['errors'] !== []) {
            return $this->asFailure(Text::t('Saved {saved, plural, =1{1 page} other{# pages}}; {failed, plural, =1{1 couldn’t be saved} other{# couldn’t be saved}}: {first}', [
                'saved' => $result['saved'],
                'failed' => count($result['errors']),
                'first' => reset($result['errors']),
            ]), $data);
        }

        return $this->asSuccess($result['saved'] > 0
            ? Text::t('Saved {count, plural, =1{1 page} other{# pages}}.', ['count' => $result['saved']])
            : Text::t('Nothing changed.'), $data);
    }

    private static function tempPath(string $token): string
    {
        return sys_get_temp_dir() . "/livehand-seo-bulk-{$token}.csv";
    }
}
