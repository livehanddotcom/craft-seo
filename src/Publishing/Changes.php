<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Events\ElementDeleted;
use CraftCms\Cms\Element\Events\ElementRestored;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Events\EntryMovedToSection;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Http\Controllers\Entries\ReassignEntriesModalController;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LiveHand\Seo\Background\PublishChanges;
use LiveHand\Seo\Plugin;

/**
 * Remembers which elements changed, and publishes the pages which use them.
 *
 * Craft clears an element's caches after everything it does to it, so there is only
 * one event to follow. A web request publishes right after its response. The rows are
 * for everything else: large changes, commands, jobs, and a request which dies.
 */
final class Changes
{
    public const TABLE = 'livehandseo_changes';
    /** How long a process has before the job takes over its rows. */
    public const GRACE_SECONDS = 120;
    private const DISPATCH_SECONDS = 5;

    /** @var array<int,true> By element ID */
    private array $elements = [];
    /** @var list<int> */
    private array $rows = [];
    private int $dispatchedAt = 0;

    public function handle(CacheTagsInvalidated|EntryMovedToSection|ElementSaved|ElementDeleted|ElementRestored $event): void
    {
        if (!Plugin::isEnabled()) {
            return;
        }
        if ($event instanceof EntryMovedToSection) {
            $this->note((int)$event->entry->id);
            return;
        }
        $element = $event->element;
        if (!$element) {
            $this->noteAuthors($event->tags);
            return;
        }
        // Craft clears a user's caches for every login. Only follow what can change a name.
        if (!$element->id || $element instanceof User === $event instanceof CacheTagsInvalidated) {
            return;
        }
        $owners = self::owners($element);
        if ($owners === null || !array_all([$element, ...$owners], self::isPublic(...))) {
            return;
        }
        if ($element->touchOwnersOnSave ?? true) {
            // It's part of every page around it, and Craft doesn't announce those if only this was saved.
            foreach ($owners as $owner) {
                if ($owner === end($owners) || self::hasAddress($owner)) {
                    $this->follow($owner);
                }
            }
        }
        if (!$owners || self::hasAddress($element)) {
            $this->follow($element);
        }
        if ($element instanceof Asset && $element->uid) {
            $uid = $element->uid;
            DB::afterCommit(static fn () => FailSafe::run(static fn () => SettingsChanged::forImages([$uid])));
        }
    }

    /**
     * Leave these pages to the job, but not the ones which use them.
     *
     * @param list<int> $ids
     */
    public static function pages(array $ids, int $attempts = 0): void
    {
        $stamp = now()->utc();
        $availableAt = $attempts ? $stamp->copy()->addSeconds(self::GRACE_SECONDS) : $stamp;
        foreach (array_chunk($ids, 1000) as $chunk) {
            DB::table(self::TABLE)->insert(array_map(static fn (int $id) => ['elementId' => $id, 'expand' => false,
                'attempts' => $attempts, 'availableAt' => $availableAt, 'dateCreated' => $stamp], $chunk));
        }
    }

    /** @param \Closure(Builder): mixed $write */
    public static function rows(array $ids, \Closure $write): void
    {
        // MariaDB scans a small table even for a list of primary keys, and would wait for the rows of open saves.
        foreach (DB::getDriverName() === 'mariadb' ? array_chunk($ids, 1) : array_filter([$ids]) as $chunk) {
            $write(DB::table(self::TABLE)->whereIntegerInRaw('id', $chunk));
        }
    }

    /**
     * The pages which use one of these elements, or have one at an address they link to.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public static function dependents(array $ids, ?int $limit = null): array
    {
        $keys = array_map(Page::elementKey(...), $ids);
        foreach (DB::table('elements_sites')->whereIntegerInRaw('elementId', $ids)->whereNotNull('uri')->get(['siteId', 'uri']) as $row) {
            if (!in_array($row->uri, ['', '__home__'], true)) {
                $keys[] = Page::uriKey((int)$row->siteId, $row->uri);
            }
        }
        $dependents = [];
        foreach (array_chunk($keys, 500) as $chunk) {
            $dependents += DB::table('livehandseo_dependencies')->whereIn('dependency', $chunk)
                ->whereIntegerNotInRaw('elementId', $ids)->distinct()->limit($limit)->pluck('elementId', 'elementId')->all();
        }
        return array_map(intval(...), array_values($dependents));
    }

    /** Craft can give a user's entries to someone else, and announces that for all entries at once. */
    private function noteAuthors(array $tags): void
    {
        if (in_array('element::'.Entry::class, $tags, true)
            && request()->route()?->getControllerClass() === ReassignEntriesModalController::class) {
            foreach (array_filter((array)request()->input('oldUserIds'), is_numeric(...)) as $id) {
                $this->note((int)$id);
            }
        }
    }

    private function follow(ElementInterface $element): void
    {
        // Uploading files or registering users writes nothing here.
        if ($element instanceof Entry || $this->isUsed((int)$element->id)) {
            $this->note((int)$element->id);
        }
    }

    /** Whether a nested element has a page of its own. It can have one on another site only. */
    private static function hasAddress(ElementInterface $element): bool
    {
        if ($element->uri) {
            return true;
        }
        $field = $element instanceof NestedElementInterface ? FailSafe::quiet($element->getField(...)) : null;
        return $field instanceof Matrix && array_any($field->siteSettings, static fn (array $site) => !empty($site['uriFormat']));
    }

    /** @return ?list<ElementInterface> The elements this one is nested in, from the inside out. Null if one is gone already. */
    private static function owners(ElementInterface $element): ?array
    {
        return FailSafe::quiet(static function () use ($element) {
            $owners = [];
            while ($element instanceof NestedElementInterface && $element = $element->getOwner()) {
                $owners[] = $element;
            }
            return $owners;
        });
    }

    private static function isPublic(ElementInterface $element): bool
    {
        return $element->getIsCanonical() && !$element->getIsDraft() && !$element->getIsRevision();
    }

    private function isUsed(int $id): bool
    {
        return (bool)FailSafe::run(static fn () => DB::table('livehandseo_dependencies')->where('dependency', Page::elementKey($id))->exists());
    }

    private function note(int $id): void
    {
        if (isset($this->elements[$id])) {
            return;
        }
        $isWeb = Later::isWeb();
        $stamp = now()->utc();
        $insert = static fn () => DB::table(self::TABLE)->insertGetId([
            'elementId' => $id, 'attempts' => (int)$isWeb,
            'availableAt' => $isWeb ? $stamp->copy()->addSeconds(self::GRACE_SECONDS) : $stamp, 'dateCreated' => $stamp,
        ]);
        try {
            // An error inside a transaction would make PostgreSQL refuse the rest of the save.
            $row = DB::transactionLevel() ? DB::transaction($insert) : $insert();
        } catch (DeadlockException $error) {
            // The database has rolled back the whole save. Craft must not carry on.
            throw $error;
        } catch (\Throwable $error) {
            FailSafe::report($error);
            $row = null;
        }
        DB::afterCommit(function () use ($id, $row, $isWeb) {
            if (!$isWeb) {
                $this->dispatch();
                return;
            }
            $this->elements[$id] = true;
            if ($row) {
                $this->rows[] = (int)$row;
            }
            Later::run('livehand-seo:changes', $this->finish(...));
        });
    }

    /** Let the job start during a long command, and look once more at its end. */
    private function dispatch(): void
    {
        if ($this->dispatchedAt <= time() - self::DISPATCH_SECONDS) {
            $this->dispatchedAt = time();
            FailSafe::run(PublishChanges::enqueue(...));
        }
        Later::run('livehand-seo:changes', PublishChanges::startIfDue(...));
    }

    /** After the response: publish a normal edit, and leave a large one to the job. */
    public function finish(): void
    {
        [$ids, $rows] = [array_keys($this->elements), $this->rows];
        $this->elements = $this->rows = [];
        if (!$ids) {
            return;
        }
        $isDone = FailSafe::run(static function () use ($ids) {
            try {
                return self::publish($ids);
            } catch (RefreshUnavailable) {
                return false;
            }
        });
        if ($isDone) {
            self::rows($rows, static fn (Builder $query) => $query->delete());
        } elseif ($isDone === false) {
            self::rows($rows, static fn (Builder $query) => $query->update(['attempts' => 0, 'availableAt' => now()->utc()]));
            PublishChanges::enqueue();
        }
        // A page which failed keeps its row, and the job tries it again in a while.
    }

    /** @return ?bool True if done, false if it's too much for a web request, and null if a page failed */
    private static function publish(array $ids): ?bool
    {
        $limit = Publisher::batchSize();
        if (count($ids) > $limit) {
            return false;
        }
        $dependents = DB::usingWritePdo(static fn () => self::dependents($ids, $limit + 1));
        $isAll = count($dependents) <= $limit;
        $failed = app(Publisher::class)->publish($isAll ? [...$ids, ...$dependents] : $ids);
        return $isAll ? ($failed ? null : true) : false;
    }
}
