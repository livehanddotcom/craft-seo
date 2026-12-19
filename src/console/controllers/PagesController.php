<?php

namespace livehand\seo\console\controllers;

use Craft;
use craft\console\Controller;
use livehand\seo\Plugin;
use yii\console\ExitCode;

class PagesController extends Controller
{
    /** A site handle. Includes its translations. */
    public ?string $site = null;

    public function options($actionID): array
    {
        return [...parent::options($actionID), 'site'];
    }

    /** Remove missing pages and queue a refresh after the plugin missed saves. */
    public function actionRefresh(): int
    {
        $site = null;
        if ($this->site !== null) {
            $site = Craft::$app->getSites()->getSiteByHandle($this->site);
            if ($site === null) {
                $this->stderr("No site with the handle “{$this->site}”.\n");

                return ExitCode::USAGE;
            }
        }
        Plugin::getInstance()->getSiteState()->recover($site);
        $this->stdout("Removed missing pages and queued the refresh.\n");

        return ExitCode::OK;
    }
}
