<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\DependencyAwareCache\Facades\DependencyCache;
use LiveHand\Seo\Engine\Document\SeoDocument;

/**
 * Pages without an entry: a template or a custom route. On one site they only differ
 * in their address, so each site keeps one version for all of them. That can't grow
 * with the addresses people make up. Craft drops it when an image in it changes, and
 * new settings or a new version of the plugin get a new key.
 */
final class TemplatePages
{
    /** Stands for the address in the version we keep. */
    private const PATH = 'livehand-seo-path';
    private const SECONDS = 86400;

    /**
     * The finished tags, as production serves them. Null if they need more work: an
     * address with a character which HTML, JSON or a URL writes differently, or robots
     * rules, which depend on the address.
     *
     * @param string $path The path within the site, '' for its home page
     */
    public static function head(Site $site, string $path): ?string
    {
        if (Rules::hasRobots() || preg_match('~^[A-Za-z0-9/_.-]*$~D', $path) !== 1) {
            return null;
        }
        $path = ltrim($path, '/');
        $kept = self::kept($site, $path);

        return $kept === null ? null : str_replace(self::PATH, self::inUrl($path), $kept['head']);
    }

    public static function document(Site $site, string $path): SeoDocument
    {
        $path = ltrim($path, '/');
        $kept = self::kept($site, $path);
        if ($kept === null) {
            $document = (new Documents())->templatePage($site, new PageSubject($site, Documents::templateUrl($site, self::inUrl($path)), $path));
        } else {
            $inUrl = self::inUrl($path);
            array_walk_recursive($kept['document'], static function (mixed &$value) use ($inUrl): void {
                if (is_string($value)) {
                    $value = str_replace(self::PATH, $inUrl, $value);
                }
            });
            $document = SeoDocument::fromArray($kept['document']);
        }
        $robots = Rules::hasRobots()
            ? Rules::robots()->robotsFor(parse_url(Documents::templateUrl($site, $path), PHP_URL_PATH) ?: '/', $document->robots) : null;

        return $robots ? $document->withRobots($robots[0]) : $document;
    }

    /** A path the way Craft writes it in a URL. */
    private static function inUrl(string $path): string
    {
        return $path !== '' && Cms::config()->routing->addTrailingSlashesToUrls && !preg_match('~\.[^/]+$~', $path) ? "$path/" : $path;
    }

    /** @return ?array{document: array<string,mixed>, head: string, tags: list<string>} Null if the site's defaults use the address */
    private static function kept(Site $site, string $path): ?array
    {
        $path = $path === '' ? '' : self::PATH;
        $key = 'livehand-seo:template-page:'.hash('xxh128',
            implode('|', [$site->id, $site->getBaseUrl(), $path, BuildVersion::loaded(), Rules::plugin(), Rules::setup()]));
        $collector = app(CacheDependencyCollector::class);
        $invalidator = app(CacheInvalidator::class);
        $kept = DependencyCache::get($key);
        if (is_array($kept) && !$invalidator->hasPending($kept['tags'])) {
            // A static cache of this page still depends on its images.
            $collector->addTags($kept['tags']);

            return $kept['document'] === null ? null : $kept;
        }
        $subject = new PageSubject($site, Documents::templateUrl($site, $path), $path);
        $dependencies = $collector->start(false);
        try {
            $document = (new Documents())->templatePage($site, $subject);
        } finally {
            $collector->stop($dependencies);
        }
        $isShared = $path === '' || !$subject->usesAddress;
        $kept = [
            'document' => $isShared ? $document->toArray() : null,
            'head' => $isShared ? Rendered::html($document, false, '') : '',
            'tags' => [...$dependencies->getTags(), PageCache::page(0)],
        ];
        // Some filesystems give out addresses which expire.
        $seconds = min(self::SECONDS, $dependencies->getDuration() ?? self::SECONDS);
        if ($seconds > 0 && !$invalidator->hasPending($kept['tags'])) {
            DependencyCache::put($key, $kept, $seconds, new TagDependency($kept['tags']));
        }

        return $isShared ? $kept : null;
    }
}
