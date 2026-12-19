<?php

namespace livehand\seo\events;

use craft\models\Site;
use yii\base\Event;

/**
 * Before an IndexNow request is sent. Set $statusCode to answer it here
 * instead (nothing is sent; the submission is logged with that status),
 * for example to send it through your own HTTP client or to hold it back.
 */
class SubmitIndexNowEvent extends Event
{
    public Site $site;

    /** @var array{host: string, key: string, keyLocation: string, urlList: list<string>} the JSON body */
    public array $request;

    public ?int $statusCode = null;
}
