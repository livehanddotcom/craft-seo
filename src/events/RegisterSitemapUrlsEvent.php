<?php

namespace livehand\seo\events;

use craft\models\Site;
use yii\base\Event;

/**
 * Lets a module add URLs to a site's custom sitemap file, next to the ones
 * set under LiveHand → Sitemaps: pages with no entry or category behind
 * them. Each is a path relative to the site or a full URL on its host, with
 * an optional lastmod (a YYYY-MM-DD string or a DateTimeInterface).
 * Sitemaps are cached for up to an hour.
 */
class RegisterSitemapUrlsEvent extends Event
{
    public Site $site;

    /** @var list<array{url: string, lastmod?: string|\DateTimeInterface|null}> */
    public array $urls = [];
}
