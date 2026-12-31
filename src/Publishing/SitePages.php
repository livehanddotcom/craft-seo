<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Site\Data\Site;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\DependencyAwareCache\Facades\DependencyCache;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LiveHand\Seo\Engine\Subject\Crumb;
use LiveHand\Seo\Feature;

/**
 * What a visit needs to know about a site's pages without an entry: the listed ones with
 * their values, and which others are known. It's kept with what these pages share (see
 * TemplatePages), so it takes no query, and it's plain data, which any cache can store.
 */
final class SitePages
{
    /** Dropped when a page is noted, listed or changed. The tags of all other pages stay. */
    public const CACHE_TAG = 'livehand-seo:template-pages';
    /** New and ignored pages of one template. An address can have something variable in it: a calendar has a page for every month. */
    public const MAX_PER_TEMPLATE = 10;
    /** New pages of one site */
    public const MAX_NEW = 200;

    private const NONE = ['listed' => [], 'known' => [], 'full' => [], 'isFull' => false];

    /** @var array<array-key,TemplatePage> The ones somebody asked for, by address */
    private array $made = [];

    /**
     * @param array{listed: array<array-key,array<string,mixed>>, known: array<array-key,array{string, string}>, full: list<string>, isFull: bool} $data
     *     By address: the rows of the listed pages, and what was last seen of every known one, with the day. Then the
     *     templates which have enough pages noted, and whether the site has.
     * @param bool $isRead Whether the database had an answer
     */
    public function __construct(public readonly array $data = self::NONE, public readonly bool $isRead = true)
    {
    }

    public static function read(int $siteId): self
    {
        if (!Feature::TemplatePages->enabled()) {
            return new self();
        }
        try {
            $rows = DB::table(PageList::TABLE)->where('siteId', $siteId)->orderBy('uri')->get([...TemplatePage::COLUMNS, 'dateUpdated']);
        } catch (QueryException $error) {
            // Between a deploy and its migrations there's no such table yet.
            FailSafe::report($error);

            return new self(isRead: false);
        }
        $data = self::NONE;
        $perTemplate = [];
        $new = 0;
        foreach ($rows as $row) {
            $page = TemplatePage::of((array)$row);
            // Somebody can add a page which hasn't been seen yet, and one which was gone can be back.
            $data['known'][$page->uri] = [$page->seen(), $page->template === null || $page->isMissing ? '' : substr((string)$row->dateUpdated, 0, 10)];
            if ($page->state === TemplatePage::LISTED) {
                $data['listed'][$page->uri] = array_diff_key((array)$row, ['dateUpdated' => true]);
                continue;
            }
            $perTemplate[(string)$page->template] = ($perTemplate[(string)$page->template] ?? 0) + 1;
            $new += (int)($page->state === TemplatePage::FOUND);
        }
        $data['full'] = array_map(strval(...), array_keys(array_filter($perTemplate, static fn (int $count) => $count >= self::MAX_PER_TEMPLATE)));
        $data['isFull'] = $new >= self::MAX_NEW;

        return new self($data);
    }

    /**
     * The known pages of a site which visitors got the last time, by address. Kept apart from the rest: most
     * "Page not found" are at addresses nobody knows, and seeing that should cost next to nothing. For an
     * hour at most, in case a page is noted while this is read.
     *
     * @return array<array-key,true>
     */
    public static function present(int $siteId): array
    {
        return DependencyCache::remember("livehand-seo:present-pages:$siteId", 3600, static fn (): array =>
            array_fill_keys(DB::table(PageList::TABLE)->where(['siteId' => $siteId, 'missing' => false])->pluck('uri')->all(), true),
            new TagDependency([self::CACHE_TAG]));
    }

    public function listed(string $uri): ?TemplatePage
    {
        return isset($this->data['listed'][$uri]) ? $this->made[$uri] ??= TemplatePage::of($this->data['listed'][$uri]) : null;
    }

    /** @return list<TemplatePage> */
    public function allListed(): array
    {
        return array_map(fn (int|string $uri) => $this->listed((string)$uri), array_keys($this->data['listed']));
    }

    public function isKnown(string $uri): bool
    {
        return isset($this->data['known'][$uri]);
    }

    /** Whether a known page is still the way it was when it was last noted. */
    public function isSame(string $uri, string $fingerprint): bool
    {
        return ($this->data['known'][$uri][0] ?? null) === $fingerprint;
    }

    /** Whether what's on it was noted today. */
    public function isFromToday(string $uri): bool
    {
        return ($this->data['known'][$uri][1] ?? null) === gmdate('Y-m-d');
    }

    /** Whether another page of this template is noted when somebody visits it. */
    public function hasRoomFor(string $template): bool
    {
        return !$this->data['isFull'] && !in_array($template, $this->data['full'], true);
    }

    /**
     * The breadcrumbs of a listed page. None if a page above it isn't listed: that may be
     * an entry, and finding out would take a query for a visit.
     *
     * @param ?string $label What the page is called
     * @return list<Crumb>
     */
    public function crumbs(TemplatePage $page, ?string $label, Site $site): array
    {
        $home = $site->getBaseUrl();
        if ($label === null || $home === null) {
            return [];
        }
        $crumbs = [new Crumb($site->getName(), $home)];
        $parts = explode('/', $page->uri);
        for ($i = 1, $n = count($parts); $i < $n; $i++) {
            $above = $this->listed(implode('/', array_slice($parts, 0, $i)));
            if (!$above) {
                return [];
            }
            $crumbs[] = new Crumb((string)$above->label(), TemplatePages::url($site, $above->uri));
        }

        return [...$crumbs, new Crumb($label, TemplatePages::url($site, $page->uri))];
    }
}
