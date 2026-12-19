<?php

namespace livehand\seo\controllers;

use Craft;
use livehand\seo\helpers\Input;
use craft\elements\User;
use craft\helpers\Cp;
use craft\models\Site;
use craft\web\Controller;
use craft\web\UploadedFile;
use livehand\seo\engine\Bulk\SeoValuesCsv;
use livehand\seo\helpers\FindingText;
use livehand\seo\Plugin;
use livehand\seo\services\BulkEditor;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * LiveHand → Bulk SEO editor: pages' SEO titles and descriptions in a
 * grid, and as CSV to edit in a spreadsheet.
 */
class BulkController extends Controller
{
    private const SESSION_KEY = 'livehandSeoBulkImport';

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Plugin::PERMISSION_BULK);
        if (!Plugin::getInstance()->getBulkEditor()->isAvailable()) {
            throw new ForbiddenHttpException('The bulk SEO editor isn’t included in this edition.');
        }

        return true;
    }

    public function actionIndex(): Response
    {
        $site = Cp::requestedSite() ?? throw new ForbiddenHttpException('You can’t edit any site.');
        $editor = Plugin::getInstance()->getBulkEditor();
        $filters = $this->filters();
        $page = max(1, (int)$this->request->getQueryParam('page', 1));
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
    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $site = $this->postedSite();
        $changes = [];
        foreach ((array)$this->request->getBodyParam('rows', []) as $id => $values) {
            if (!ctype_digit((string)$id) || !is_array($values)) {
                continue;
            }
            $change = array_intersect_key($values, ['title' => true, 'description' => true]);
            if ($change !== []) {
                $changes[(int)$id] = array_map(Input::text(...), $change);
            }
        }

        return $this->respond(Plugin::getInstance()->getBulkEditor()->save($site, $changes, $this->user()));
    }

    /** "Use the defaults": clears the SEO title and description of the chosen pages. */
    public function actionClear(): ?Response
    {
        $this->requirePostRequest();
        $site = $this->postedSite();
        $ids = array_filter(array_map('intval', (array)$this->request->getBodyParam('ids', [])));
        $changes = array_fill_keys($ids, ['title' => '', 'description' => '']);

        return $this->respond(Plugin::getInstance()->getBulkEditor()->save($site, $changes, $this->user()));
    }

    /** Every page that matches the filters, as CSV. */
    public function actionExport(): Response
    {
        $site = Cp::requestedSite() ?? throw new ForbiddenHttpException('You can’t edit any site.');
        $csv = Plugin::getInstance()->getBulkEditor()->exportCsv($site, $this->filters(), $this->user());

        return $this->response->sendContentAsFile($csv, 'seo-' . $site->handle . '-' . date('Y-m-d') . '.csv', ['mimeType' => 'text/csv']);
    }

    /** The upload form. */
    public function actionImport(): Response
    {
        $site = Cp::requestedSite() ?? throw new ForbiddenHttpException('You can’t edit any site.');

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
    public function actionPreviewImport(): Response
    {
        $this->requirePostRequest();
        $site = $this->postedSite();
        $file = UploadedFile::getInstanceByName('file');
        $error = match (true) {
            $file === null || $file->getHasError() => Craft::t('livehand-seo', 'Choose a CSV file to import.'),
            $file->size > SeoValuesCsv::MAX_BYTES => Craft::t('livehand-seo', 'The file is too large.'),
            default => null,
        };
        $csv = $error === null ? (string)file_get_contents((string)$file?->tempName) : '';
        if ($error === null && !mb_check_encoding($csv, 'UTF-8')) {
            $error = Craft::t('livehand-seo', 'Save the file as UTF-8 CSV and try again.');
        }
        if ($error !== null) {
            $this->setFailFlash($error);

            return $this->redirect('livehand/seo/bulk/import?site=' . $site->handle);
        }

        $token = bin2hex(random_bytes(16));
        file_put_contents(self::tempPath($token), $csv);
        Craft::$app->getSession()->set(self::SESSION_KEY, $token);

        $plan = Plugin::getInstance()->getBulkEditor()->planImport($site, $csv, $this->user());
        // Skipped rows by reason, the first 20 of each listed (see _skipped):
        // grouped here, as a whole file of them would be slow in Twig.
        $skippedGroups = [];
        foreach ($plan['skipped'] as $skip) {
            $group = &$skippedGroups[$skip['message']];
            $group ??= [];
            $group[] = ['label' => $skip['line'] ? Craft::t('livehand-seo', 'line {line}', ['line' => $skip['line']]) : '–'];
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
    public function actionRunImport(): Response
    {
        $this->requirePostRequest();
        $site = $this->postedSite();
        $token = Input::text($this->request->getRequiredBodyParam('token'));
        $session = Craft::$app->getSession();
        if (!preg_match('/^[a-f0-9]{32}$/', $token) || $session->get(self::SESSION_KEY) !== $token || !is_file(self::tempPath($token))) {
            $this->setFailFlash(Craft::t('livehand-seo', 'The uploaded file has expired. Upload it again.'));

            return $this->redirect('livehand/seo/bulk/import?site=' . $site->handle);
        }
        $csv = (string)file_get_contents(self::tempPath($token));
        @unlink(self::tempPath($token));
        $session->remove(self::SESSION_KEY);

        $editor = Plugin::getInstance()->getBulkEditor();
        $user = $this->user() ?? throw new ForbiddenHttpException();
        $plan = $editor->planImport($site, $csv, $user);
        $result = $editor->applyImport($site, $plan['changes'], $user);
        if ($result === null) {
            $this->setSuccessFlash(Craft::t('livehand-seo', 'Saving {count} pages in the background.', ['count' => count($plan['changes'])]));
        } elseif ($result['errors'] !== []) {
            $this->setFailFlash(Craft::t('livehand-seo', 'Saved {saved, plural, =1{1 page} other{# pages}}; {failed, plural, =1{1 couldn’t be saved} other{# couldn’t be saved}}: {first}', [
                'saved' => $result['saved'],
                'failed' => count($result['errors']),
                'first' => reset($result['errors']),
            ]));
        } else {
            $this->setSuccessFlash(Craft::t('livehand-seo', 'Saved {count, plural, =1{1 page} other{# pages}}.', ['count' => $result['saved']]));
        }

        return $this->redirect('livehand/seo/bulk?site=' . $site->handle);
    }

    // Helpers ------------------------------------------------------------------

    /** @return array{source: string|null, issue: string|null, search: string|null} */
    private function filters(): array
    {
        $param = fn(string $name): ?string => ($value = trim((string)$this->request->getParam($name, ''))) !== '' ? $value : null;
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
        $site = Craft::$app->getSites()->getSiteById((int)$this->request->getRequiredBodyParam('siteId'))
            ?? throw new BadRequestHttpException('Unknown site');
        if (Craft::$app->getIsMultiSite() && !$this->user()?->can('editSite:' . $site->uid)) {
            throw new ForbiddenHttpException('You can’t edit this site.');
        }

        return $site;
    }

    private function user(): ?User
    {
        $user = Craft::$app->getUser()->getIdentity();

        return $user instanceof User ? $user : null;
    }

    /** @param array{saved: int, unchanged: int, errors: array<int, string>} $result */
    private function respond(array $result): ?Response
    {
        $data = ['saved' => $result['saved'], 'unchanged' => $result['unchanged'], 'errors' => $result['errors']];
        if ($result['errors'] !== []) {
            return $this->asFailure(Craft::t('livehand-seo', 'Saved {saved, plural, =1{1 page} other{# pages}}; {failed, plural, =1{1 couldn’t be saved} other{# couldn’t be saved}}: {first}', [
                'saved' => $result['saved'],
                'failed' => count($result['errors']),
                'first' => reset($result['errors']),
            ]), $data);
        }

        return $this->asSuccess($result['saved'] > 0
            ? Craft::t('livehand-seo', 'Saved {count, plural, =1{1 page} other{# pages}}.', ['count' => $result['saved']])
            : Craft::t('livehand-seo', 'Nothing changed.'), $data);
    }

    private static function tempPath(string $token): string
    {
        return Craft::$app->getPath()->getTempPath() . "/livehand-seo-bulk-{$token}.csv";
    }
}
