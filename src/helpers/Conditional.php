<?php

namespace livehand\seo\helpers;

use Craft;
use craft\web\Request;
use yii\web\Response;

/**
 * ETags for the files crawlers fetch again and again (sitemaps, llms.txt,
 * Markdown versions): a crawler that sends back the ETag of an unchanged
 * file gets a 304 and no body.
 */
final class Conditional
{
    public static function send(Response $response, string $body): void
    {
        $etag = '"' . md5($body) . '"';
        $response->getHeaders()->set('ETag', $etag);
        $request = Craft::$app->getRequest();
        $sent = $request instanceof Request ? (string)$request->getHeaders()->get('If-None-Match') : '';
        // Weak comparison (RFC 9110): a proxy or compression may have sent it on as W/"…".
        $sentTags = array_map(static fn(string $tag): string => (string)preg_replace('~^W/~', '', trim($tag)), explode(',', $sent));
        if ($sent !== '' && (in_array($etag, $sentTags, true) || in_array('*', $sentTags, true))) {
            $response->setStatusCode(304);
            $response->data = '';

            return;
        }
        $response->data = $body;
    }
}
