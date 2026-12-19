<?php

namespace livehand\seo\helpers;

use craft\base\Batchable;
use craft\base\ElementInterface;
use craft\commerce\elements\db\ProductQuery;
use craft\db\Query;
use craft\db\Table;
use craft\elements\db\CategoryQuery;
use craft\elements\db\ElementQuery;
use craft\elements\db\EntryQuery;
use Generator;

/**
 * Hands a batched job every page of an element query, a window of element
 * IDs at a time: each item is ['lastId' => int, 'elements' => list of the
 * window's elements in every site the query covers].
 *
 * Why not Craft's QueryBatcher: it pages with OFFSET/LIMIT over the whole
 * element query, and on MySQL that query joins elements_sites and sorts.
 * With 100,000 entries in five sites, every slice (and every count) sorts
 * half a million rows: about ten seconds each, for a hundred pages. Here,
 * the IDs come from the elements table alone, walking its primary key from
 * a cursor (milliseconds at any depth), and the element query only runs
 * for those IDs.
 *
 * The job carries the cursor ($afterId) and the count between batches, so
 * neither is worked out again. A range of IDs ($fromId, $untilId) lets
 * several jobs share the pages (see RefreshDocuments::queue()).
 */
final class ElementWindows implements Batchable
{
    /**
     * @param ElementQuery<array-key, ElementInterface> $query the pages to go through; its order is replaced
     * @param int $afterId go through IDs after this one (the job's cursor)
     * @param int|null $total the candidate count, if already known
     * @param int $fromId only IDs after this one (where the range starts; the cursor moves, this doesn't)
     * @param int|null $untilId only IDs up to this one; null for no limit
     */
    public function __construct(
        private readonly ElementQuery $query,
        private readonly int $size,
        private readonly int $afterId = 0,
        private ?int $total = null,
        private readonly int $fromId = 0,
        private readonly ?int $untilId = null,
    ) {
    }

    /** Whether a slice was gone through to the end and the IDs ran out. */
    private bool $ranDry = false;

    /** Candidate element IDs, from the elements table (plus the type's own table to narrow it). */
    public function candidates(): Query
    {
        $query = (new Query())
            ->from(['elements' => Table::ELEMENTS])
            ->where([
                'elements.type' => $this->query->elementType,
                'elements.dateDeleted' => null,
                'elements.draftId' => null,
                'elements.revisionId' => null,
            ]);

        if ($this->query instanceof EntryQuery) {
            // Nested entries (Matrix and the like) have no section and no URI.
            $query->innerJoin(['entries' => Table::ENTRIES], '[[entries.id]] = [[elements.id]]')
                ->andWhere(['not', ['entries.sectionId' => null]])
                ->andFilterWhere(['entries.typeId' => $this->query->typeId]);
        } elseif ($this->query instanceof CategoryQuery) {
            $query->innerJoin(['categories' => Table::CATEGORIES], '[[categories.id]] = [[elements.id]]')
                ->andFilterWhere(['categories.groupId' => $this->query->groupId]);
        } elseif ($this->query instanceof ProductQuery && $this->query->typeId !== null) {
            $query->innerJoin(['products' => '{{%commerce_products}}'], '[[products.id]] = [[elements.id]]')
                ->andWhere(['products.typeId' => $this->query->typeId]);
        }

        if ($this->fromId > 0) {
            $query->andWhere(['>', 'elements.id', $this->fromId]);
        }
        if ($this->untilId !== null) {
            $query->andWhere(['<=', 'elements.id', $this->untilId]);
        }

        return $query;
    }

    /**
     * IDs that split the candidates into $parts ranges of about the same
     * size: part 1 is up to and including the first, the last part runs
     * after the last one. Fewer when there are too few candidates.
     *
     * @return list<int>
     */
    public function boundaries(int $parts): array
    {
        $total = $this->total();
        $bounds = [];
        for ($part = 1; $part < $parts; $part++) {
            $offset = intdiv($total * $part, $parts) - 1;
            if ($offset < 0) {
                continue;
            }
            $id = $this->candidates()
                ->select(['elements.id'])
                ->orderBy(['elements.id' => SORT_ASC])
                ->offset($offset)
                ->limit(1)
                ->scalar();
            if ($id !== false && $id !== null && (int)$id > (int)(end($bounds) ?: 0)) {
                $bounds[] = (int)$id;
            }
        }

        return $bounds;
    }

    /** How many candidate IDs there are: the job's total, worked out once. */
    public function total(): int
    {
        return $this->total ??= (int)$this->candidates()->count();
    }

    /**
     * In windows. Some may hold no pages (no URI, disabled site, other
     * filters). At least one: Craft's batched job works out its progress
     * by dividing by this, and pages can appear after the count (the
     * slice still finds them; with none, it runs dry and the job ends).
     */
    public function count(): int
    {
        return max(1, (int)ceil($this->total() / $this->size));
    }

    /**
     * $offset is ignored: the cursor says where to carry on, so a slice
     * never pages through what came before.
     *
     * @return Generator<int, array{lastId: int, elements: list<ElementInterface>}>
     */
    public function getSlice(int $offset, int $limit): Generator
    {
        $ids = array_map('intval', $this->candidates()
            ->select(['elements.id'])
            ->andWhere(['>', 'elements.id', $this->afterId])
            ->orderBy(['elements.id' => SORT_ASC])
            ->limit($limit * $this->size)
            ->column());

        // Loaded a window at a time, as the job gets to it: memory stays flat.
        foreach (array_chunk($ids, $this->size) as $window) {
            $query = (clone $this->query)->id($window);
            // Sorted here, not by the database: its rows hold all of each
            // element's content, and sorting them cost MySQL a third of
            // the query.
            $query->orderBy = null;
            $elements = $query->all();
            usort($elements, static fn(ElementInterface $a, ElementInterface $b): int => [$a->id, $a->siteId] <=> [$b->id, $b->siteId]);

            yield ['lastId' => (int)end($window), 'elements' => $elements];
        }

        // Reached only when the job went through every window of the slice.
        if (count($ids) < $limit * $this->size) {
            $this->ranDry = true;
        }
    }

    /**
     * Whether there's nothing after the last slice. The count can be off by
     * the time the job gets there (elements deleted meanwhile); the job
     * then stops here instead of queuing empty batches.
     */
    public function ranDry(): bool
    {
        return $this->ranDry;
    }
}
