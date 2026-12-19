<?php

namespace livehand\seo\jobs;

use Craft;
use craft\elements\User;
use craft\queue\BaseJob;
use livehand\seo\helpers\Jobs;
use livehand\seo\Plugin;
use yii\queue\RetryableJobInterface;

/**
 * Saves a large import from the bulk SEO editor: SEO titles and
 * descriptions for many pages in one site, as the person who imported it
 * (their permissions are checked again for each page). Nothing is saved
 * if, by the time it runs, they're no longer active or may no longer use
 * the bulk editor.
 */
class SaveSeoValues extends BaseJob implements RetryableJobInterface
{
    public int $siteId;

    public int $userId;

    /** @var array<int, array{title?: string, description?: string}> by element ID */
    public array $changes = [];

    public function execute($queue): void
    {
        $site = Craft::$app->getSites()->getSiteById($this->siteId);
        // Active users only (the query's default status), who may still use the editor.
        $user = User::find()->id($this->userId)->one();
        $editor = Plugin::getInstance()->getBulkEditor();
        if ($site === null || !$user instanceof User || !$user->can(Plugin::PERMISSION_BULK) || !$editor->isAvailable()) {
            Craft::warning("Bulk SEO import for user {$this->userId} not saved: the user is gone, inactive or may no longer use the bulk editor.", __METHOD__);

            return;
        }
        $chunks = array_chunk($this->changes, 25, true);
        $errors = [];
        foreach ($chunks as $i => $chunk) {
            $this->setProgress($queue, $i / count($chunks), Craft::t('livehand-seo', '{done} of {total} pages', ['done' => $i * 25, 'total' => count($this->changes)]));
            $result = $editor->save($site, $chunk, $user);
            $errors += $result['errors'];
        }
        foreach ($errors as $id => $message) {
            Craft::warning("Bulk SEO import didn’t save element {$id}: {$message}", __METHOD__);
        }
    }

    /** Each page is saved like an edit-page save; allow about a second each, and at least the default. */
    public function getTtr(): int
    {
        return max(300, count($this->changes) * 2);
    }

    /** Saving again would save the pages already saved a second time, with another revision. */
    public function canRetry($attempt, $error): bool
    {
        return false;
    }

    protected function defaultDescription(): ?string
    {
        return Jobs::describe('Saving imported SEO titles and descriptions');
    }
}
