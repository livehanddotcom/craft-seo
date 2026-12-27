<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use Illuminate\Support\Facades\DB;

/**
 * Tells a real edit from an entry which was only saved again, so the dates in the
 * sitemap mean something. Never change what goes in here or how it's written: it
 * would give every page of every site a new date.
 */
final readonly class ContentHash
{
    private const DEPTH = 8;

    /**
     * @param array<int,array<int,?string>> $content By entry and site ID
     * @param array<int,array<int,list<array>>> $nested The rows of nested elements by owner and site ID, for all levels
     */
    private function __construct(private array $content, private array $nested) {}

    /**
     * Do this before loading the entries. If one is saved in between, it gets the hash of
     * what was there before, and still counts as edited the next time it's published.
     *
     * @param list<int> $ids
     * @param list<int> $sites
     */
    public static function read(array $ids, array $sites): self
    {
        $content = [];
        foreach (DB::table('elements_sites')->whereIntegerInRaw('elementId', $ids)->whereIntegerInRaw('siteId', $sites)
            ->get(['elementId', 'siteId', 'content']) as $row) {
            $content[$row->elementId][$row->siteId] = $row->content;
        }

        return new self($content, self::nested($ids, $sites));
    }

    /** @return list<int> The entries, and everything nested in them */
    public function elements(): array
    {
        return array_keys($this->nested);
    }

    public function of(Page $page): string
    {
        $entry = $page->entry;

        return hash('sha256', hash('xxh128', self::encode([
            $entry->title,
            $entry->slug,
            $entry->uri,
            self::withoutEmptyValues($this->content[$entry->id][$entry->siteId] ?? null),
            self::tree((int)$entry->id, (int)$entry->siteId, $this->nested),
        ]), true));
    }

    /**
     * @param list<int> $owners
     * @param list<int> $sites
     * @return array<int,array<int,list<array>>>
     */
    private static function nested(array $owners, array $sites): array
    {
        $nested = [];
        for ($depth = 0; $owners && $depth < self::DEPTH; ++$depth) {
            $rows = DB::table('elements_owners as o')->join('elements as e', 'e.id', '=', 'o.elementId')
                ->join('elements_sites as s', 's.elementId', '=', 'o.elementId')
                ->whereIntegerInRaw('o.ownerId', $owners)->whereIntegerInRaw('s.siteId', $sites)
                ->whereNull(['e.dateDeleted', 'e.draftId', 'e.revisionId'])
                ->orderBy('o.ownerId')->orderBy('o.sortOrder')->orderBy('o.elementId')
                ->get(['o.ownerId', 'o.elementId', 'o.sortOrder', 's.siteId', 'e.enabled', 's.enabled as siteEnabled', 's.title', 's.slug', 's.content']);
            $nested += array_fill_keys($owners, []);
            $owners = [];
            foreach ($rows as $row) {
                $nested[$row->ownerId][$row->siteId][] = [(int)$row->ownerId, (int)$row->elementId, (int)$row->sortOrder,
                    (bool)$row->enabled, (bool)$row->siteEnabled, $row->title, $row->slug,
                    self::withoutEmptyValues(is_string($row->content) ? $row->content : null)];
                if (!isset($nested[$row->elementId])) {
                    $owners[$row->elementId] = (int)$row->elementId;
                }
            }
            $owners = array_values($owners);
        }

        return $nested;
    }

    private static function tree(int $id, int $site, array $nested): array
    {
        $rows = [];
        $owners = [$id];
        for ($depth = 0; $owners && $depth < self::DEPTH; ++$depth) {
            $next = [];
            foreach ($owners as $owner) {
                foreach ($nested[$owner][$site] ?? [] as $row) {
                    $rows[] = $row;
                    $next[$row[1]] = $row[1];
                }
            }
            sort($next);
            $owners = $next;
        }

        return $rows;
    }

    private static function encode(array $values): string
    {
        return json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private static function withoutEmptyValues(?string $content): ?string
    {
        if ($content === null || (!str_contains($content, '[]') && !str_contains($content, 'null') && !str_contains($content, '""') && !str_contains($content, 'false'))) {
            return $content;
        }
        $values = json_decode($content, true);
        if (!is_array($values) || array_is_list($values)) {
            return $content;
        }
        // false: a Lightswitch that's off, written for the first time on a re-save.
        $kept = array_filter($values, static fn (mixed $value): bool => $value !== [] && $value !== null && $value !== '' && $value !== false);
        if (count($kept) === count($values)) {
            return $content;
        }

        return $kept === [] ? null : self::encode($kept);
    }
}
