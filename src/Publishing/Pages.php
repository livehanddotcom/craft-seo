<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Entry\Elements\Entry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The stored output: one row for each live entry and site. */
final class Pages
{
    public const TABLE = 'livehandseo_pages';

    /**
     * The stored pages of one site, or all, which are live in Craft right now: `p` is
     * ours, and `e`, `s` and `n` are Craft's elements, elements_sites and entries.
     * Whether a page is live is always read from Craft, so an expired, disabled or
     * deleted entry is gone from every list at once, whatever we have stored. An entry
     * without a section is a nested one which has an address of its own.
     */
    public static function live(?int $siteId): Builder
    {
        return self::whereLive(DB::table(self::TABLE.' as p')
            ->join('elements as e', 'e.id', '=', 'p.elementId')
            ->join('elements_sites as s', static fn ($join) => $join->on('s.elementId', '=', 'p.elementId')->on('s.siteId', '=', 'p.siteId'))
            ->join('entries as n', 'n.id', '=', 'p.elementId')
            ->when($siteId !== null, static fn (Builder $query) => $query->where('p.siteId', $siteId)));
    }

    /** Everything visitors can open right now, stored or not, of any element type. `e`, `s` and `n` as above. */
    public static function inCraft(): Builder
    {
        return self::whereLive(DB::table('elements_sites as s')
            ->join('elements as e', 'e.id', '=', 's.elementId')->leftJoin('entries as n', 'n.id', '=', 's.elementId'));
    }

    /**
     * What visitors can open at these addresses. Craft ignores capitals in an address,
     * but only MySQL and MariaDB do so without being asked to.
     *
     * @param list<string> $uris
     */
    public static function at(array $uris): Builder
    {
        $connection = DB::connection();

        return self::inCraft()->whereIn($connection->isMysql() ? 's.uri' : DB::raw('lower('.$connection->getQueryGrammar()->wrap('s.uri').')'),
            array_map(static fn (string $uri) => $uri === '' ? Element::HOMEPAGE_URI : mb_strtolower($uri), $uris));
    }

    private static function whereLive(Builder $query): Builder
    {
        return $query->where(['e.enabled' => true, 'e.archived' => false, 's.enabled' => true])
            ->whereNull(['e.dateDeleted', 'e.draftId', 'e.revisionId'])
            // Only entries have dates.
            ->where(static fn (Builder $query) => $query->whereNull('n.id')->orWhere(static function (Builder $query) {
                if (Cms::config()->staticStatuses) {
                    $query->where('n.status', Entry::STATUS_LIVE);
                    return;
                }
                // Craft counts the whole current minute as now.
                $now = now()->utc()->endOfMinute();
                $query->where('n.postDate', '<=', $now)
                    ->where(static fn (Builder $query) => $query->whereNull('n.expiryDate')->orWhere('n.expiryDate', '>', $now));
            }));
    }

    /** The pages in the sitemaps of one site, or all. */
    public static function listed(?int $siteId): Builder
    {
        return self::live($siteId)->where('p.listed', true);
    }

    public static function pack(string $text): string
    {
        return 'z1:'.base64_encode((string)gzdeflate($text, 6));
    }

    public static function unpack(?string $packed): ?string
    {
        if ($packed === null || !str_starts_with($packed, 'z1:')) {
            return null;
        }
        $data = base64_decode(substr($packed, 3), true);
        // A damaged row is the same as none.
        $text = $data === false ? false : @gzinflate($data);
        return $text === false ? null : $text;
    }

    public static function decode(?string $packed): ?array
    {
        $data = json_decode((string)self::unpack($packed), true);
        return is_array($data) ? $data : null;
    }

    public static function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Whether a stored page was made from the entry as it is now. A move changes only its address. */
    public static function isCurrent(?object $row, Entry $entry): bool
    {
        return $row?->source !== null && $row->source === self::date($entry->dateUpdated) && $row->url === self::url($entry);
    }

    /**
     * An entry's address as visitors get it. Craft adds the tokens of a request to every
     * address it makes, and anyone can send one.
     */
    public static function url(Entry $entry): ?string
    {
        $request = request();
        $isPlain = $request->siteToken() === null && $request->getToken() === null && !$request->isPreview();

        return $isPlain ? $entry->getUrl() : Visitor::guest($entry->getUrl(...));
    }

    /**
     * Whether an entry has a page of its own. One at "faq#shipping" is a place on
     * another page: the part after the # never reaches the server.
     */
    public static function isPage(Entry $entry): bool
    {
        return $entry->uri !== null && $entry->uri !== '' && !str_contains($entry->uri, '#');
    }

    /**
     * Whether visitors can see this entry. A new block of a draft isn't marked as a
     * draft itself, and Craft can already have given it an address.
     */
    public static function isPublic(Entry $entry): bool
    {
        return $entry->getStatus() === Entry::STATUS_LIVE && !self::isDraft($entry);
    }

    /** Whether this is a draft or revision, or part of one. */
    public static function isDraft(Entry $entry): bool
    {
        // The owner of a nested entry can be gone already.
        return !$entry->getIsCanonical() || (FailSafe::quiet(static fn () => ElementHelper::isDraftOrRevision($entry)) ?? true);
    }

    /** The last part of an address, by which pages are compared with a missing one. */
    public static function slug(Entry $entry): ?string
    {
        // A capital İ becomes two characters, so the longest address could get too long for its column.
        return $entry->uri === Element::HOMEPAGE_URI ? null : mb_substr(mb_strtolower(Str::afterLast((string)$entry->uri, '/')), 0, 255);
    }

    /** Craft's dates are stored in UTC, in whole seconds. */
    public static function date(?\DateTimeInterface $date): ?string
    {
        return $date ? gmdate('Y-m-d H:i:s', $date->getTimestamp()) : null;
    }
}
