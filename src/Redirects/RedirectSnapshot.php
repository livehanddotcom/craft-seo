<?php

declare(strict_types=1);

namespace LiveHand\Seo\Redirects;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\DB;
use LiveHand\Seo\Engine\Redirect\MatchType;
use LiveHand\Seo\Engine\Redirect\PatternMatcher;
use LiveHand\Seo\Engine\Redirect\Redirect;
use LiveHand\Seo\Engine\Redirect\RedirectPath;
use LiveHand\Seo\Engine\Redirect\RedirectStore;
use LiveHand\Seo\Engine\Redirect\RedirectUrl;
use LiveHand\Seo\Publishing\Pages;

/**
 * Every enabled exact redirect, the live pages at the addresses they use,
 * and where their pages live now, loaded up front in a few batched
 * queries. Health checks trace thousands of redirects against it without
 * a query per step. It answers exactly as Redirects::store() would.
 *
 * Pattern redirects can lead anywhere, so addresses that weren't loaded up
 * front (and pages not loaded) are looked up live, once each.
 */
final class RedirectSnapshot implements RedirectStore
{
    private const CHUNK = 500;

    /** Craft's URI for a site's home page. */
    private const HOME_URI = '__home__';

    /** @var array<string, Redirect> by "siteId|path" ("|path" for every site) */
    private array $redirects = [];

    /** @var array<string, bool> live pages by "siteId|uri" (lowercase), and whether they stay (have no expiry date) */
    private array $pages = [];

    /** @var array<string, string|null> element URLs by "elementId|siteId" */
    private array $elementUrls = [];

    /** @var array<string, true> normalized paths whose pages were loaded */
    private array $loadedPaths = [];

    private PatternMatcher $patterns;

    private int $primarySiteId;

    /** @var array<int, string> */
    private array $siteUrls;

    /** @param list<array<string, mixed>> $rows enabled redirect rows, oldest first; none if redirects aren't served */
    public function __construct(array $rows)
    {
        $this->primarySiteId = (int)app(Sites::class)->getPrimarySite()->id;
        $this->siteUrls = Redirects::siteUrls();
        $paths = [];
        $elements = [];
        $patterns = [];
        foreach ($rows as $row) {
            $redirect = Redirects::fromRow($row);
            if ($redirect === null) {
                continue;
            }
            if ($redirect->matchType !== MatchType::Exact) {
                $patterns[] = $row;
                continue;
            }
            // The oldest wins, as in Redirects::find().
            $this->redirects[$redirect->siteId . '|' . $redirect->source] ??= $redirect;
            $paths[$redirect->source] = true;
            $destination = $redirect->destination;
            if ($destination !== null && RedirectPath::isAbsolute($destination)) {
                $destination = RedirectUrl::locate($destination, $this->siteUrls)[1] ?? null;
            }
            if ($destination !== null) {
                $paths[RedirectPath::normalize($destination)] = true;
            }
            if ($redirect->elementId !== null) {
                $elements[$redirect->siteId ?? (string)$this->primarySiteId][$redirect->elementId] = true;
            }
        }
        $this->loadPages(array_keys($paths));
        $this->loadElementUrls($elements);

        $this->patterns = Redirects::matcher($patterns);
    }

    public function find(string $path, ?string $siteId): ?Redirect
    {
        $key = RedirectPath::normalize($path);
        if ($siteId !== null && isset($this->redirects["$siteId|$key"])) {
            return $this->redirects["$siteId|$key"];
        }

        // Patterns capture from the path as given, case kept.
        return $this->redirects["|$key"] ?? $this->patterns->find($path, $siteId);
    }

    public function elementUrl(string $elementId, ?string $siteId): ?string
    {
        $siteId ??= (string)$this->primarySiteId;
        $key = "$elementId|$siteId";
        if (!array_key_exists($key, $this->elementUrls)) {
            $this->loadElementUrls([$siteId => [$elementId => true]]);
        }

        return $this->elementUrls[$key];
    }

    public function hasPage(string $path, ?string $siteId): bool
    {
        return $this->page($path, $siteId) !== null;
    }

    public function pageStays(string $path, ?string $siteId): bool
    {
        return $this->page($path, $siteId) === true;
    }

    public function pathOf(string $url, ?string $siteId): ?string
    {
        return Redirects::pathOf($url, $siteId, $this->siteUrls);
    }

    /** Whether the live page at an address stays, or null if there is none. */
    private function page(string $path, ?string $siteId): ?bool
    {
        $path = RedirectPath::normalize($path);
        if (!isset($this->loadedPaths[$path])) {
            $this->loadPages([$path]);
        }

        return $this->pages[($siteId ?? $this->primarySiteId) . '|' . ($path === '' ? self::HOME_URI : $path)] ?? null;
    }

    /**
     * Loads the pages at these addresses in one go, for callers that know
     * up front which they'll ask about.
     *
     * @param list<string> $paths
     */
    public function preloadPages(array $paths): void
    {
        $new = [];
        foreach ($paths as $path) {
            $normalized = RedirectPath::normalize($path);
            if (!isset($this->loadedPaths[$normalized])) {
                $new[$normalized] = true;
            }
        }
        if ($new !== []) {
            $this->loadPages(array_keys($new));
        }
    }

    // Loading ----------------------------------------------------------------

    /**
     * Live pages at any of these addresses, in any site: the same test as
     * Redirects::store().
     *
     * @param list<string|int> $paths normalized (numeric paths come back as ints from array_keys)
     */
    private function loadPages(array $paths): void
    {
        foreach (array_chunk(array_map('strval', $paths), self::CHUNK) as $chunk) {
            $this->loadedPaths += array_fill_keys($chunk, true);
            foreach (Pages::at($chunk)->get(['s.siteId', 's.uri', 'n.expiryDate']) as $row) {
                $this->pages[$row->siteId . '|' . mb_strtolower((string)$row->uri)] = $row->expiryDate === null;
            }
        }
    }

    /**
     * Where each automatic redirect's page lives now, by site. Pages that
     * aren't live (disabled, expired, deleted) have no URL, as in
     * Redirects::store().
     *
     * @param array<string|int, array<string|int, true>> $bySite element IDs by site ID
     */
    private function loadElementUrls(array $bySite): void
    {
        foreach ($bySite as $siteId => $ids) {
            $ids = array_map('intval', array_keys($ids));
            foreach ($ids as $id) {
                $this->elementUrls["$id|$siteId"] ??= null; // not live, unless found below
            }
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                foreach (self::byType($chunk) as $type => $typeIds) {
                    foreach ($type::find()->id($typeIds)->siteId((int)$siteId)->all() as $element) {
                        $this->elementUrls[$element->id . '|' . $siteId] = $element->getUrl();
                    }
                }
            }
        }
    }

    /**
     * @param list<int> $ids
     * @return array<class-string<ElementInterface>, list<int>>
     */
    private static function byType(array $ids): array
    {
        $types = [];
        $rows = DB::table('elements')->whereIn('id', $ids)->get(['id', 'type']);
        foreach ($rows as $row) {
            $type = (string)$row->type;
            if (is_subclass_of($type, ElementInterface::class)) {
                $types[$type][] = (int)$row->id;
            }
        }

        return $types;
    }
}
