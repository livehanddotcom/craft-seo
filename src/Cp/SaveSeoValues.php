<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Feature;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\Queue\Job;
use LiveHand\Seo\Plugin;

final class SaveSeoValues extends Job
{
    public int $tries = 1;
    public int $timeout = 300;

    public function __construct(public int $siteId, public int $userId, public array $changes)
    {
        parent::__construct();
        $this->timeout = max(300, count($changes) * 2);
    }

    protected function defaultDescription(): string
    {
        return Text::prep('Saving imported SEO titles and descriptions');
    }

    public function handle(BulkEditor $editor): void
    {
        if (!Plugin::isEnabled()) {
            $this->fail('The SEO plugin is turned off. Turn it on, then retry this job.');
            return;
        }
        $site = app(Sites::class)->getSiteById($this->siteId);
        $user = User::find()->id($this->userId)->status(User::STATUS_ACTIVE)->one();
        if (!Feature::BulkEditor->enabled() || !$site || !$user || !$user->can(Plugin::PERMISSION_BULK)
            || (app(Sites::class)->isMultiSite() && !$user->can('editSite:'.$site->uid))) {
            logger()->warning("Bulk SEO import for user {$this->userId} not saved: the user is gone, inactive or may no longer use the bulk editor.");

            return;
        }

        foreach (array_chunk($this->changes, 25, true) as $index => $chunk) {
            $total = count($this->changes);
            $this->setProgress((int)($index * 2500 / $total), Text::prep('{done} of {total} pages', ['done' => $index * 25, 'total' => $total]));
            $result = $editor->save($site, $chunk, $user);
            foreach ($result['errors'] as $id => $message) {
                logger()->warning("Bulk SEO import didn’t save element {$id}: {$message}");
            }
        }
    }
}
