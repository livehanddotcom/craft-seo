<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\DependencyAwareCache\Facades\DependencyCache;
use LiveHand\Seo\Engine\Document\MainHeading;
use LiveHand\Seo\Engine\Document\SeoDocument;

/**
 * Pages without an entry: a template or a custom route. On one site they only differ
 * in their address and in their name, which is their main heading. So each site keeps
 * one version for all without a name, and a fixed number of pages with one. That can't
 * grow with the addresses people make up. Craft drops it when an image in it changes,
 * and new settings or a new version of the plugin get a new key.
 */
final class TemplatePages
{
    /** Stands for the address in the version we keep. */
    private const PATH = 'livehand-seo-path';
    /** The pages a site keeps tags of their own for. Two with the same place take turns. */
    private const PLACES = 500;
    private const SECONDS = 86400;

    /**
     * The finished tags, as production serves them. Null if they need more work: an
     * address with a character which HTML, JSON or a URL writes differently, or robots
     * rules, which depend on the address.
     *
     * @param string $path The path within the site, '' for its home page
     * @param ?string $html The finished page, which gives it its name
     */
    public static function head(Site $site, string $path, ?string $html = null): ?string
    {
        if (Rules::hasRobots()) {
            return null;
        }
        $path = ltrim($path, '/');
        $kept = self::kept($site, $path);
        $title = self::title($path, $html, $kept);
        if ($title !== null || $kept['document'] === null) {
            return self::own($site, $path, $title, $kept)['head'];
        }

        return preg_match('~^[A-Za-z0-9/_.-]*$~D', $path) === 1 ? str_replace(self::PATH, self::inUrl($path), $kept['head']) : null;
    }

    /** @param ?string $html The finished page, which gives it its name */
    public static function document(Site $site, string $path, ?string $html = null): SeoDocument
    {
        $path = ltrim($path, '/');
        $kept = self::kept($site, $path);
        $title = self::title($path, $html, $kept);
        if ($title !== null || $kept['document'] === null) {
            $kept = self::own($site, $path, $title, $kept);
        } else {
            $inUrl = self::inUrl($path);
            array_walk_recursive($kept['document'], static function (mixed &$value) use ($inUrl): void {
                if (is_string($value)) {
                    $value = str_replace(self::PATH, $inUrl, $value);
                }
            });
        }
        $document = SeoDocument::fromArray($kept['document']);
        $robots = Rules::hasRobots()
            ? Rules::robots()->robotsFor(parse_url(Documents::templateUrl($site, $path), PHP_URL_PATH) ?: '/', $document->robots) : null;

        return $robots ? $document->withRobots($robots[0]) : $document;
    }

    /** A path the way Craft writes it in a URL. */
    private static function inUrl(string $path): string
    {
        return $path !== '' && Cms::config()->routing->addTrailingSlashesToUrls && !preg_match('~\.[^/]+$~', $path) ? "$path/" : $path;
    }

    /** The main heading. None for the home page, which is named after the site. */
    private static function title(string $path, ?string $html, array $kept): ?string
    {
        return $html === null || $path === '' ? null : MainHeading::in($html, $kept['siteName']);
    }

    /**
     * A page which can't use the site's version, as it has a name or the site's defaults use
     * the address. Only the last one of each address: a heading can follow what people search for.
     *
     * @return array{document: array<string,mixed>, head: string}
     */
    private static function own(Site $site, string $path, ?string $title, array $kept): array
    {
        $key = "livehand-seo:own-page:$site->id:".crc32($path) % self::PLACES;
        $of = hash('xxh128', serialize([$kept['id'], $path, $title]));
        $own = $kept['id'] === null ? null : DependencyCache::get($key);
        if (is_array($own) && $own['of'] === $of) {
            return $own;
        }
        // With what the site's version has looked up, this needs no queries.
        $documents = new Documents(lookups: new Lookups($kept['images'], [$site->id => $kept['group']]));
        $document = $documents->templatePage($site,
            new PageSubject($site, Documents::templateUrl($site, self::inUrl($path)), $path, $documents->lookups, $title));
        $own = ['of' => $of, 'document' => $document->toArray(), 'head' => Rendered::html($document, false, '')];
        // Some databases don't store an address which isn't valid text.
        if ($kept['id'] !== null && mb_check_encoding($path, 'UTF-8')) {
            DependencyCache::put($key, $own, self::SECONDS);
        }

        return $own;
    }

    /**
     * @return array{id: ?string, document: ?array<string,mixed>, head: string, siteName: string, group: string, images: array<string,?array<string,mixed>>, tags: list<string>}
     *     Without a document if the site's defaults use the address, and without an ID if it can't be kept
     */
    private static function kept(Site $site, string $path): array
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

            return $kept;
        }
        $documents = new Documents();
        $subject = new PageSubject($site, Documents::templateUrl($site, $path), $path, $documents->lookups);
        $dependencies = $collector->start(false);
        try {
            $document = $documents->templatePage($site, $subject);
        } finally {
            $collector->stop($dependencies);
        }
        $isShared = $path === '' || !$subject->usesAddress;
        $kept = [
            'id' => bin2hex(random_bytes(8)),
            'document' => $isShared ? $document->toArray() : null,
            'head' => $isShared ? Rendered::html($document, false, '') : '',
            'siteName' => $documents->defaults->siteName($site),
            'group' => $documents->lookups->group($site),
            'images' => $documents->lookups->images(),
            'tags' => [...$dependencies->getTags(), PageCache::page(0)],
        ];
        // Some filesystems give out addresses which expire.
        $seconds = min(self::SECONDS, $dependencies->getDuration() ?? self::SECONDS);
        if ($seconds > 0 && !$invalidator->hasPending($kept['tags'])) {
            DependencyCache::put($key, $kept, $seconds, new TagDependency($kept['tags']));
        } else {
            $kept['id'] = null;
        }

        return $kept;
    }
}
