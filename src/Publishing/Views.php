<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Entry\Elements\Entry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LiveHand\Seo\Background\SiteState;
use LiveHand\Seo\Engine\Document\OpenGraph;
use LiveHand\Seo\Engine\Document\SeoDocument;
use LiveHand\Seo\Engine\Markdown\MarkdownPage;
use Throwable;

/**
 * What visitors get for a live entry.
 *
 * The stored output only counts if it was made from the entry as it is now. If not,
 * the page is rendered on the spot. So nobody waits for a worker to see an edit, and
 * a page which was hidden or moved is right at once, even if no job ever runs.
 */
final class Views
{
    /** Of many visitors to a page which isn't published yet, one publishes it. */
    private const PUBLISH_SECONDS = 60;
    /** How long to leave a page which fails, and its log entry, alone. */
    private const FAILURE_SECONDS = 300;

    /**
     * The finished tags, as production serves them. This is what nearly every visit needs.
     *
     * @return ?string Null if the page has to be rendered for them, and $canRender is false
     */
    public static function head(Entry $entry, bool $canRender = true): ?string
    {
        $row = self::row($entry, ['head']);
        $isCurrent = Pages::isCurrent($row, $entry);
        $head = $isCurrent ? Pages::unpack($row->head) : null;
        if ($head !== null || !$canRender) {
            return $head;
        }
        $page = self::render($entry, $isCurrent);

        return $page ? $page->head() : Rendered::html(self::fallback($entry), false, '');
    }

    /**
     * What the tags are made of, and whether the page has a Markdown version.
     *
     * @return ?array{SeoDocument, bool} Null if the page has to be rendered for this, and $canRender is false
     */
    public static function tags(Entry $entry, bool $canRender = true): ?array
    {
        return self::find([$entry], $canRender)[0] ?? null;
    }

    public static function document(Entry $entry): SeoDocument
    {
        return self::find([$entry])[0][0];
    }

    /**
     * @template TKey of array-key
     * @param array<TKey,Entry> $entries
     * @return array<TKey,SeoDocument>
     */
    public static function documents(array $entries): array
    {
        return array_map(static fn (array $tags) => $tags[0], self::find($entries));
    }

    /** @return ?array{string, string} The page as Markdown and its canonical URL, or null without text which may be published */
    public static function markdown(Entry $entry): ?array
    {
        $row = self::row($entry, ['policy', 'document', 'text']);
        $isCurrent = Pages::isCurrent($row, $entry);
        if ($isCurrent && $row->text === null) {
            return null;
        }
        // The rules can have changed since.
        $isCurrent = $isCurrent && $row->policy === Rules::text();
        $data = $isCurrent ? Pages::decode($row->text) : null;
        if ($data) {
            return [(new MarkdownPage(...$data))->toMarkdown(), Pages::decode($row->document)['canonical'] ?? $row->url];
        }
        $page = self::render($entry, $isCurrent);

        return $page?->text ? [$page->text->toMarkdown(), $page->document->canonical ?? $page->text->url] : null;
    }

    /**
     * @template TKey of array-key
     * @param array<TKey,Entry> $entries
     * @return array<TKey,array{SeoDocument, bool}> If $canRender is false, only those which don't have to be rendered
     */
    private static function find(array $entries, bool $canRender = true): array
    {
        $rows = [];
        $ids = array_values(array_unique(array_map(static fn (Entry $entry) => (int)$entry->id, $entries)));
        $sites = array_values(array_unique(array_map(static fn (Entry $entry) => (int)$entry->siteId, $entries)));
        foreach (DB::table(Pages::TABLE)->whereIntegerInRaw('elementId', $ids)->whereIntegerInRaw('siteId', $sites)
            ->get(['elementId', 'siteId', 'source', 'url', 'document']) as $row) {
            $rows["$row->elementId:$row->siteId"] = $row;
        }

        return array_filter(array_map(static function (Entry $entry) use ($rows, $canRender) {
            $row = $rows["$entry->id:$entry->siteId"] ?? null;
            $isCurrent = Pages::isCurrent($row, $entry);
            $data = $isCurrent ? Pages::decode($row->document) : null;
            if ($data) {
                return [SeoDocument::fromArray($data), isset($data['_text'])];
            }
            $page = $canRender ? self::render($entry, $isCurrent) : null;

            return match (true) {
                $page !== null => [$page->document, $page->text !== null],
                $canRender => [self::fallback($entry), false],
                default => null,
            };
        }, $entries));
    }

    /** @param list<string> $columns */
    private static function row(Entry $entry, array $columns): ?object
    {
        return DB::table(Pages::TABLE)->where(['elementId' => $entry->id, 'siteId' => $entry->siteId])
            ->first(['source', 'url', ...$columns]);
    }

    /**
     * The page as it is now, or null if it can't be rendered.
     *
     * @param bool $isDamaged Whether the stored page is up to date, but can't be read
     */
    private static function render(Entry $entry, bool $isDamaged): ?Rendered
    {
        // Craft works this site's address out from the request, so a stored page can have another one.
        $isOwnAddress = SiteState::dependsOnRequest($entry->getSite());
        if (!$isOwnAddress) {
            // It's published in a moment, and only then can a cache keep it.
            Output::expire();
        }
        $failure = "livehand-seo:failure:$entry->id:$entry->siteId";
        $page = null;
        if (!Cache::has($failure)) {
            try {
                $page = app(Publisher::class)->render($entry);
            } catch (Throwable $error) {
                if (Cache::add($failure, true, self::FAILURE_SECONDS)) {
                    FailSafe::report($error);
                }
            }
        }
        if (!$page) {
            Output::expire();
        } elseif (!$isOwnAddress && Publisher::canPublish() && Cache::add("livehand-seo:view:$entry->id", true, self::PUBLISH_SECONDS)) {
            $id = (int)$entry->id;
            Later::run("livehand-seo:view:$id", static function () use ($id, $isDamaged) {
                if ($isDamaged) {
                    // Its hashes still match. Without them every column is written again.
                    DB::table(Pages::TABLE)->where('elementId', $id)->update(['served' => null, 'rest' => null]);
                }
                app(Publisher::class)->publish([$id]);
            });
        }

        return $page;
    }

    /** For an entry which can't be rendered: its last tags, with the address and indexing it has now. */
    private static function fallback(Entry $entry): SeoDocument
    {
        $now = (new Documents())->indexing(new Page($entry));
        $data = Pages::decode(self::row($entry, ['document'])?->document);
        if (!$data) {
            return $now;
        }
        $last = SeoDocument::fromArray($data);
        $social = $last->openGraph;

        // No links to its translations, because they can have changed as well.
        return new SeoDocument(
            title: $last->title,
            description: $last->description,
            robots: $now->robots,
            canonical: $now->canonical,
            openGraph: $social ? new OpenGraph(type: $social->type, title: $social->title, description: $social->description,
                url: $now->canonical, siteName: $social->siteName, locale: $social->locale, image: $social->image) : null,
            twitterCard: $last->twitterCard,
            jsonLd: $last->jsonLd,
            extraTags: $last->extraTags,
        );
    }
}
