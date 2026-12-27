<?php

declare(strict_types=1);

namespace LiveHand\Seo\Redirects;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Events\ElementDeleted;
use CraftCms\Cms\Element\Events\ElementDeletedForSite;
use CraftCms\Cms\Element\Events\ElementDeleting;
use CraftCms\Cms\Element\Events\ElementDeletingForSite;
use CraftCms\Cms\Element\Events\ElementRestored;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Element\Events\ElementSlugAndUriUpdated;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\GarbageCollection\Events\RunningGarbageCollection;
use Illuminate\Support\Facades\DB;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\FailSafe;
use LiveHand\Seo\Publishing\Pages;

/**
 * Follows pages of every element type to their new addresses, by comparing where
 * visitors find a page on each site before and after a save.
 *
 * @phpstan-type Address object{uri: string, isKnown: bool, isLive: bool}
 */
final class ElementChanges
{
    /** @var \WeakMap<Element,array<int,Address>> Where a page was before this save or deletion, by site ID. */
    private \WeakMap $before;

    public function __construct()
    {
        $this->before = new \WeakMap();
    }

    public function handle(ElementSaving|ElementSaved|ElementSlugAndUriUpdated|ElementDeleting|ElementDeleted|ElementDeletingForSite|ElementDeletedForSite|ElementRestored|RunningGarbageCollection $event): void
    {
        FailSafe::run(function () use ($event) {
            if (!Plugin::isEnabled()) {
                return;
            }
            if ($event instanceof RunningGarbageCollection) {
                app(NotFoundLog::class)->prune();
                return;
            }
            $element = $event->element;
            if (!$element instanceof Element || !$element::hasUris() || !$element->getIsCanonical() || $element->getIsDraft()) {
                return;
            }
            if (!$element->id) {
                $this->before[$element] = [];
                return;
            }
            // Most nested entries have no address. The others can be part of a draft.
            if ($element instanceof Entry && !$element->sectionId && ($element->uri === null || Pages::isDraft($element))) {
                return;
            }
            $id = (int)$element->id;
            // Craft saves the other sites' versions as part of this one, which compares all of them.
            $main = $element->propagating && $element->propagatingFrom instanceof Element ? $element->propagatingFrom : $element;
            if ($event instanceof ElementSaving) {
                if ($main === $element || !isset($this->before[$main])) {
                    $this->before[$element] = self::addresses($id);
                }
            } elseif ($event instanceof ElementSaved) {
                if ($main === $element || isset($this->before[$element])) {
                    self::compare($id, $this->before[$element] ?? []);
                    unset($this->before[$element]);
                }
            } elseif ($event instanceof ElementSlugAndUriUpdated) {
                self::compare($id, (string)$event->oldUri, (int)$element->siteId);
            } elseif ($event instanceof ElementDeleting) {
                $this->before[$element] = $element->trashed ? [] : self::addresses($id);
            } elseif ($event instanceof ElementDeletingForSite) {
                $this->before[$element] = self::addresses($id, (int)$element->siteId);
            } elseif ($event instanceof ElementRestored) {
                DB::afterCommit(static fn () => FailSafe::run(static fn () => app(NotFoundLog::class)->restored($id)));
                self::compare($id, []);
            } else {
                self::logRemoved($element, self::live($this->before[$element] ?? []));
                unset($this->before[$element]);
            }
        });
    }

    /**
     * @param array<int,Address>|string $before By site ID, or the old address if that's all which changed
     * @param ?int $site The only site to compare
     */
    private static function compare(int $id, array|string $before, ?int $site = null): void
    {
        // Applying a draft saves its page inside a transaction, which can still roll everything back.
        DB::afterCommit(static fn () => FailSafe::run(static function () use ($id, $before, $site) {
            $after = self::addresses($id, $site);
            if (is_string($before)) {
                $before = array_map(static fn (object $page) => (object)(['uri' => $before] + (array)$page), $after);
            }
            $redirects = app(Redirects::class);
            $isMoved = false;
            if (Feature::Redirects->enabled() && Plugin::settings()->autoRedirects) {
                foreach ($after as $siteId => $page) {
                    $old = $before[$siteId] ?? null;
                    if ($old?->isKnown && $old->uri !== $page->uri) {
                        $isMoved = true;
                        FailSafe::run(static fn () => DB::transaction(static fn () => $redirects->moved($id, $siteId, $old, $page), 3));
                    }
                }
            }
            [$wasLive, $isLive] = [self::live($before), self::live($after)];
            if ($new = array_diff_assoc($isLive, $wasLive)) {
                // Whatever was missing here has an answer now, and so have the old addresses which lead here.
                $old = $redirects->isServing() ? $redirects->oldAddresses($id, array_keys($new)) : [];
                foreach ($new as $siteId => $uri) {
                    FailSafe::run(static fn () => app(NotFoundLog::class)->forget([$uri, ...$old[$siteId] ?? []], $siteId));
                }
            }
            if ($isMoved || $new || array_diff_assoc($wasLive, $isLive)) {
                app(RedirectChecks::class)->invalidateLater();
            }
        }));
    }

    /** @param array<int,string> $addresses By site ID */
    private static function logRemoved(Element $element, array $addresses): void
    {
        if (!$addresses) {
            return;
        }
        [$id, $title] = [(int)$element->id, (string)$element->title];
        DB::afterCommit(static function () use ($id, $title, $addresses) {
            $log = app(NotFoundLog::class);
            if ($log->isLogging()) {
                FailSafe::run(static fn () => $log->deleted($id, $title, array_diff($addresses, [Element::HOMEPAGE_URI])));
            }
            app(RedirectChecks::class)->invalidateLater();
        });
    }

    /**
     * Where a page is on each site, whether visitors can open it there, and whether they
     * know that address: also if it has expired, but not before it's published. Nobody
     * asks the server for "faq#shipping", which is a place on another page.
     *
     * @return array<int,Address> By site ID
     */
    private static function addresses(int $id, ?int $site = null): array
    {
        $rows = DB::table('elements_sites as s')->join('elements as e', 'e.id', '=', 's.elementId')
            ->leftJoin('entries as n', 'n.id', '=', 's.elementId')->useWritePdo()
            ->where('s.elementId', $id)->when($site, static fn ($query) => $query->where('s.siteId', $site))
            // While Craft publishes a new page, its row still says that it's a draft.
            ->whereNull(['e.draftId', 'e.dateDeleted'])->whereNotNull('s.uri')->where('s.uri', '<>', '')
            ->get(['s.siteId', 's.uri', 's.enabled as isSiteEnabled', 'e.enabled as isEnabled',
                'n.id as entryId', 'n.postDate', 'n.expiryDate', 'n.status']);
        $isStatic = Cms::config()->staticStatuses;
        $now = Pages::date(now()->endOfMinute());
        $addresses = [];
        foreach ($rows as $row) {
            // The same rules as Pages::inCraft(). Only entries have dates.
            $isExpired = $isStatic ? $row->status === Entry::STATUS_EXPIRED : $row->expiryDate !== null && $row->expiryDate <= $now;
            $isPublished = $row->entryId === null
                || ($isStatic ? $isExpired || $row->status === Entry::STATUS_LIVE : $row->postDate !== null && $row->postDate <= $now);
            $isKnown = $row->isEnabled && $row->isSiteEnabled && $isPublished && strpbrk($row->uri, '?#') === false;
            $addresses[(int)$row->siteId] = (object)['uri' => $row->uri, 'isKnown' => $isKnown, 'isLive' => $isKnown && !$isExpired];
        }
        return $addresses;
    }

    /**
     * @param array<int,Address> $addresses
     * @return array<int,string> The addresses visitors can open, by site ID
     */
    private static function live(array $addresses): array
    {
        return array_map(static fn (object $page) => $page->uri, array_filter($addresses, static fn (object $page) => $page->isLive));
    }
}
