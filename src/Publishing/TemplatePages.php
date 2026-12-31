<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use Closure;
use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\DependencyAwareCache\Facades\DependencyCache;
use LiveHand\Seo\Engine\Document\Image;
use LiveHand\Seo\Engine\Document\MainHeading;
use LiveHand\Seo\Engine\Document\SeoDocument;
use LiveHand\Seo\Feature;

/**
 * Pages without an entry: a template or a custom route. On one site they only differ
 * in their address and in their name, which is their main heading. So each site keeps
 * one version for all without a name, and a fixed number of pages with one. That can't
 * grow with the addresses people make up. Craft drops it when an image in it changes,
 * and new settings or a new version of the plugin get a new key.
 *
 * The ones somebody has listed (see PageList) can have values of their own. They're kept
 * with the site's version, so these pages take no query either.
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
        $own = self::own($site, $path, $html, $kept);
        if ($own) {
            return $own['head'];
        }

        return preg_match('~^[A-Za-z0-9/_.-]*$~D', $path) === 1 ? str_replace(self::PATH, self::inUrl($path), $kept['head']) : null;
    }

    /** @param ?string $html The finished page, which gives it its name */
    public static function document(Site $site, string $path, ?string $html = null): SeoDocument
    {
        $path = ltrim($path, '/');
        $kept = self::kept($site, $path);
        $own = self::own($site, $path, $html, $kept);
        if ($own) {
            $kept = $own;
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

    /** The address of a page, the way Craft writes it. */
    public static function url(Site $site, string $path): string
    {
        return Documents::templateUrl($site, self::inUrl($path));
    }

    private static function pagesIn(array $kept): SitePages
    {
        return $kept['pages'] === null ? new SitePages() : new SitePages($kept['pages']);
    }

    /** A path the way Craft writes it in a URL. */
    private static function inUrl(string $path): string
    {
        return $path !== '' && Cms::config()->routing->addTrailingSlashesToUrls && !preg_match('~\.[^/]+$~', $path) ? "$path/" : $path;
    }

    /**
     * A page which can't use the site's version, as it has a name, somebody has listed it, or
     * the site's defaults use the address. Only the last one of each address: a heading can
     * follow what people search for. Null if it can.
     *
     * @return ?array{document: array<string,mixed>, head: string}
     */
    private static function own(Site $site, string $path, ?string $html, array $kept): ?array
    {
        $pages = self::pagesIn($kept);
        if ($kept['pages'] !== null) {
            Visits::expect($path, $pages, $kept['siteName']);
        }
        // The home page is named after the site, and has a version for itself, with its values.
        $heading = $html === null || $path === '' ? null : MainHeading::in($html, $kept['siteName']);
        $listed = $path === '' ? null : $pages->listed($path);
        $title = $listed ? $listed->label($heading) : $heading;
        if ($title === null && !$listed && $kept['document'] !== null) {
            return null;
        }
        $key = "livehand-seo:own-page:$site->id:".crc32($path) % self::PLACES;
        $of = hash('xxh128', serialize([$kept['id'], $path, $title,
            $listed ? [$listed->overrides->toArray(), $pages->crumbs($listed, $title, $site)] : null]));
        $own = $kept['id'] === null ? null : self::find($key);
        if ($own && $own['of'] === $of) {
            return $own;
        }
        // With what has been looked up before, this needs no query.
        [$document, $tags, $seconds] = self::collect(static function () use ($site, $path, $kept, $pages, $listed, $heading, $title): SeoDocument {
            $images = $kept['images'] + ($listed && $kept['id'] !== null ? self::picture($site, $listed, $kept['id']) : []);
            $documents = new Documents(lookups: new Lookups($images, [$site->id => $kept['group']], [$site->id => $pages]));

            return ($listed ? $documents->resolvePage($site, $listed, $heading, hasRules: false)
                : $documents->templatePage($site, new PageSubject($site, self::url($site, $path), $path, $documents->lookups, $title)))->document;
        });
        $own = ['of' => $of, 'document' => $document->toArray(), 'head' => Rendered::html($document, false, ''), 'tags' => $tags];
        // Some databases don't store an address which isn't valid text.
        if ($kept['id'] !== null && mb_check_encoding($path, 'UTF-8')) {
            self::keep($key, $own, $seconds);
        }

        return $own;
    }

    /**
     * The picture somebody chose for a page. It's kept apart from its tags: those are made anew for
     * every heading, and that can be another one on every visit ("Good morning").
     *
     * @param string $version The ID of the site's version
     * @return array<string,?array<string,mixed>> As Lookups::images() gives them
     */
    private static function picture(Site $site, TemplatePage $page, string $version): array
    {
        $ref = (string)$page->overrides->ogImageRef;
        if (!ctype_digit($ref)) {
            return [];
        }
        $key = "livehand-seo:page-picture:$version:$ref";
        $kept = self::find($key);
        if (!$kept) {
            $lookups = new Lookups();
            [, $tags, $seconds] = self::collect(static fn (): ?Image => $lookups->socialImage($ref, $site));
            $kept = ['images' => $lookups->images(), 'tags' => $tags];
            // The page has to know when its address expires, so one which does is looked up every time.
            if ($seconds === self::SECONDS) {
                self::keep($key, $kept, $seconds);
            }
        }

        return $kept['images'];
    }

    /**
     * @return array{id: ?string, document: ?array<string,mixed>, head: string, siteName: string, group: string, images: array<string,?array<string,mixed>>, pages: ?array<string,mixed>, tags: list<string>}
     *     Without a document if the site's defaults use the address, without an ID if it can't be
     *     kept, and without pages if nobody knows them (see SitePages)
     */
    private static function kept(Site $site, string $path): array
    {
        $path = $path === '' ? '' : self::PATH;
        $key = 'livehand-seo:template-page:'.hash('xxh128',
            implode('|', [$site->id, $site->getBaseUrl(), $path, BuildVersion::loaded(), Rules::plugin(), Rules::setup()]));
        $kept = self::find($key);
        if ($kept) {
            return $kept;
        }
        // Somebody can save a page while this reads the old values. Then it's not kept.
        $asRead = new TagDependency([SitePages::CACHE_TAG, PageCache::page(0)]);
        $asRead->evaluate(DependencyCache::store());
        $documents = new Documents();
        $pages = $documents->lookups->sitePages((int)$site->id);
        $home = $path === '' ? $pages->listed('') : null;
        $subject = new PageSubject($site, Documents::templateUrl($site, $path), $path, $documents->lookups);
        [$document, $tags, $seconds] = self::collect(static fn () => $home
            ? $documents->resolvePage($site, $home, hasRules: false)->document : $documents->templatePage($site, $subject)->document);
        $isShared = $path === '' || !$subject->usesAddress;
        $made = [
            'document' => $isShared ? $document->toArray() : null,
            'head' => $isShared ? Rendered::html($document, false, '') : '',
            'siteName' => $documents->defaults->siteName($site),
            'group' => $documents->lookups->group($site),
            'images' => $documents->lookups->images(),
        ];
        $kept = $made + [
            // The same for as long as all this is. So noting a page doesn't outdate the versions of others.
            'id' => hash('xxh128', serialize([$key, $made])),
            'pages' => Feature::TemplatePages->enabled() && $pages->isRead ? $pages->data : null,
            'tags' => [...$tags, PageCache::page(0)],
        ];
        $isKept = $pages->isRead && self::keep($key, $kept, $seconds, [SitePages::CACHE_TAG]);
        if ($isKept && $asRead->isChanged(DependencyCache::store())) {
            DependencyCache::forget($key);
            $isKept = false;
        }
        if (!$isKept) {
            $kept['id'] = null;
        }

        return $kept;
    }

    /**
     * @template T
     * @param Closure(): T $make
     * @return array{T, list<string>, int} What was made, what it depends on, and for how many seconds it's good
     */
    private static function collect(Closure $make): array
    {
        $collector = app(CacheDependencyCollector::class);
        $dependencies = $collector->start(false);
        try {
            $made = $make();
        } finally {
            $collector->stop($dependencies);
        }

        // Some filesystems give out addresses which expire.
        return [$made, $dependencies->getTags(), min(self::SECONDS, $dependencies->getDuration() ?? self::SECONDS)];
    }

    private static function find(string $key): ?array
    {
        $value = DependencyCache::get($key);
        // One from before an update can lack something.
        if (!is_array($value) || !isset($value['tags']) || app(CacheInvalidator::class)->hasPending($value['tags'])) {
            return null;
        }
        // A static cache of this page still depends on its images.
        app(CacheDependencyCollector::class)->addTags($value['tags']);

        return $value;
    }

    /**
     * @param array{tags: list<string>} $value
     * @param list<string> $more Tags which outdate it, but say nothing about the page
     * @return bool Whether it could be kept
     */
    private static function keep(string $key, array $value, int $seconds, array $more = []): bool
    {
        if ($seconds < 1 || app(CacheInvalidator::class)->hasPending($value['tags'])) {
            return false;
        }

        return DependencyCache::put($key, $value, $seconds, new TagDependency([...$value['tags'], ...$more]));
    }
}
