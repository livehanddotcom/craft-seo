<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Site\Data\Site;
use Illuminate\Support\Facades\DB;
use LiveHand\Seo\Engine\Document\Image;
use LiveHand\Seo\Engine\Subject\FoundVideo;
use LiveHand\Seo\Engine\Video\VideoLink;
use LiveHand\Seo\Plugin;

/** What the pages of one batch look up together: default images, parent pages, videos, and what their fields point to. */
final class Lookups
{
    /** @var array<string,array{?Image}> */
    private array $images = [];
    /** @var array<string,array{?array{id: int, url: ?string, title: string}}> */
    private array $parents = [];
    /** @var array<string,?object> What we know about each video */
    private array $videos = [];
    /** @var array<string,true> */
    private array $used = [];
    /** @var array<int,array<int,array<int,list<int>>>> Element IDs by owner, field and site ID (0 for all sites) */
    private array $references = [];
    /** @var list<int> The elements we know the references of */
    private array $owners = [];
    /** @var ?array<int,array<int,list<int>>> The entries and Content Blocks nested in them, by owner and field ID */
    private ?array $nested = null;

    /**
     * @param array<string,?array<string,mixed>> $images What images() gave another time
     * @param array<int,string> $groups The groups of sites which are known, as group() gives them
     * @param array<int,SitePages> $sitePages The pages without an entry of sites which are known
     */
    public function __construct(array $images = [], private array $groups = [], private array $sitePages = [])
    {
        $this->images = array_map(static fn (?array $image) => [$image ? Image::fromArray($image) : null], $images);
    }

    /** @return array<string,?array<string,mixed>> The images looked up so far, to keep them */
    public function images(): array
    {
        return array_map(static fn (array $found) => $found[0]?->toArray(), $this->images);
    }

    /** The UID of a site's group, which Craft asks the database for once in each request. */
    public function group(Site $site): string
    {
        return $this->groups[$site->id] ??= $site->getGroup()->uid;
    }

    /** A site's pages without an entry. */
    public function sitePages(int $siteId): SitePages
    {
        return $this->sitePages[$siteId] ??= SitePages::read($siteId);
    }

    /** @param string $ref The ID or UID of an asset */
    public function socialImage(string $ref, Site $site): ?Image
    {
        return ($this->images["$site->id:$ref"] ??= [Page::assetImage($ref, $site, true)])[0];
    }

    /** @param string $ref The UID of an asset */
    public function logo(string $ref, Site $site): ?Image
    {
        return ($this->images["$site->id:logo:$ref"] ??= [Page::assetImage($ref, $site)])[0];
    }

    /** @return ?array{id: int, url: ?string, title: string} */
    public function parent(int $siteId, string $uri): ?array
    {
        return ($this->parents["$siteId:$uri"] ??= [self::findParent($siteId, $uri)])[0];
    }

    /**
     * Load the videos these entries had the last time, all at once. Most still have the same.
     *
     * @param list<int> $entries
     */
    public function loadVideos(array $entries): void
    {
        if (count($entries) < 2 || !Plugin::settings()->foundVideos) {
            return;
        }
        $keys = DB::table('livehandseo_dependencies')->whereIntegerInRaw('elementId', $entries)
            ->where('dependency', 'like', 'video:%')->selectRaw('substring(dependency, 7)');
        foreach (DB::table('livehandseo_videos')->whereIn('videoKey', $keys)->get(['videoKey', 'details', 'fetchedAt', 'failed']) as $row) {
            $this->videos[$row->videoKey] = $row;
        }
    }

    /**
     * Craft's own records of what the fields of these elements point to: relations, links
     * and reference tags. Unlike a query for them, these include what isn't live.
     *
     * @param list<int> $owners
     */
    public function loadReferences(array $owners): void
    {
        $this->owners = $owners;
        $columns = ['sourceId', 'fieldId', 'sourceSiteId', 'targetId'];
        $links = DB::table('fieldreferences')->whereIntegerInRaw('sourceId', $owners)->select($columns);
        foreach (DB::table('relations')->whereIntegerInRaw('sourceId', $owners)->select($columns)->unionAll($links)->get() as $row) {
            $this->references[$row->sourceId][$row->fieldId][(int)$row->sourceSiteId][] = (int)$row->targetId;
        }
    }

    /** @return list<int> */
    public function references(ElementInterface $owner, FieldInterface $field): array
    {
        $found = [$this->references[(int)$owner->id][(int)$field->id] ?? []];
        if ($field instanceof ElementContainerFieldInterface && !$field instanceof Matrix) {
            // A rich text shows its entries with the site's templates, and those can use anything in them.
            foreach ($this->inside((int)$owner->id, (int)$field->id) as $id) {
                array_push($found, ...array_values($this->references[$id] ?? []));
            }
        }

        return array_merge(...array_map(static fn (array $bySite) => [...$bySite[0] ?? [], ...$bySite[(int)$owner->siteId] ?? []], $found));
    }

    /** @return list<int> The entries in a field, and everything nested in those */
    private function inside(int $owner, int $field): array
    {
        if ($this->nested === null) {
            $this->nested = [];
            foreach (DB::table('elements_owners as o')->leftJoin('entries as e', 'e.id', '=', 'o.elementId')->leftJoin('contentblocks as b', 'b.id', '=', 'o.elementId')
                ->whereIntegerInRaw('o.ownerId', $this->owners)->get(['o.ownerId', 'e.fieldId', 'b.fieldId as blockFieldId', 'o.elementId']) as $row) {
                $this->nested[$row->ownerId][(int)($row->fieldId ?? $row->blockFieldId)][] = (int)$row->elementId;
            }
        }
        $found = [];
        $ids = $this->nested[$owner][$field] ?? [];
        while (($id = array_pop($ids)) !== null) {
            if (!isset($found[$id])) {
                $found[$id] = true;
                array_push($ids, ...array_merge(...array_values($this->nested[$id] ?? [])));
            }
        }

        return array_keys($found);
    }

    public function video(VideoLink $link): ?FoundVideo
    {
        $key = $link->key();
        if (!array_key_exists($key, $this->videos)) {
            $this->videos[$key] = DB::table('livehandseo_videos')->where('videoKey', $key)->first(['details', 'fetchedAt', 'failed']);
        }
        $row = $this->videos[$key];
        if (!isset($this->used[$key])) {
            $this->used[$key] = true;
            FetchVideo::refresh($link, $row);
        }
        $details = json_decode($row->details ?? 'null', true);

        // Links to one video can differ, in the code of an unlisted one.
        return is_array($details) ? $link->video($details) : null;
    }

    private static function findParent(int $siteId, string $uri): ?array
    {
        $entry = self::entryAt($siteId, $uri);
        return $entry ? ['id' => (int)$entry->id, 'url' => $entry->getUrl(), 'title' => trim((string)$entry->title)] : null;
    }

    /** The entry which visitors see at an address. The home page has an empty one. */
    public static function entryAt(int $siteId, string $uri): ?Entry
    {
        // Craft's enabled-only lookup also returns pending and expired entries.
        $found = app(Elements::class)->getElementByUri($uri, $siteId, true);

        return $found instanceof Entry && Pages::isPublic($found) ? $found : null;
    }
}
