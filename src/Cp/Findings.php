<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LiveHand\Seo\Engine\Checks\CanonicalTarget;
use LiveHand\Seo\Engine\Checks\Catalog;
use LiveHand\Seo\Engine\Checks\Finding;
use LiveHand\Seo\Engine\Checks\PageChecks;
use LiveHand\Seo\Engine\Checks\Severity;
use LiveHand\Seo\Engine\Document\SeoDocument;
use LiveHand\Seo\Engine\Redirect\RedirectStore;
use LiveHand\Seo\Engine\Resolve\Resolution;
use LiveHand\Seo\Publishing\Pages;
use LiveHand\Seo\Redirects\RedirectChecks;
use LiveHand\Seo\Redirects\RedirectSnapshot;
use LiveHand\Seo\Redirects\Redirects;

final class Findings
{
    public const DUPLICATE_CHECKS = [
        'title.duplicate' => 'titleKey',
        'description.duplicate' => 'descriptionKey',
    ];

    /** Site-wide checks of canonical URLs against other pages and redirects. */
    public const CANONICAL_CHECKS = ['canonical.broken', 'canonical.redirects'];
    private const SEVERITY_ORDER = [
        Severity::Critical->value => 0,
        Severity::Warning->value => 1,
        Severity::Opportunity->value => 2,
        Severity::Info->value => 3,
    ];

    public static function facts(SeoDocument $document, ?string $url): array
    {
        return [
            'indexable' => PageChecks::isIndexable($document, $url),
            'titleKey' => PageChecks::duplicateKey($document->title),
            'descriptionKey' => PageChecks::duplicateKey($document->description),
        ];
    }

    public function forPage(Resolution $resolution, ?string $url, int $siteId, ?int $canonicalId, array $altGaps = [], array $fields = []): array
    {
        $findings = PageChecks::run($resolution, $url, $altGaps, $fields);
        foreach ($findings as $finding) {
            if ($finding->id === 'canonical.elsewhere' && is_string($finding->data['canonical'] ?? null)) {
                $target = $this->checkCanonical($finding->data['canonical']);
                if ($target !== null) {
                    $findings[] = $target;
                }
            }
        }
        $facts = self::facts($resolution->document, $url);
        if ($facts['indexable']) {
            foreach (self::DUPLICATE_CHECKS as $id => $column) {
                $count = $facts[$column] !== null ? $this->sharingCount($column, $facts[$column], $siteId, $canonicalId) : 0;
                if ($count > 0) {
                    $findings[] = Finding::of($id, ['count' => $count]);
                }
            }
        }

        return self::sorted($findings);
    }

    public function counts(int|array|null $siteId): array
    {
        $counts = DB::table('livehandseo_findings')->select('checkId')->selectRaw('count(*) as total')
            ->when($siteId, fn ($query) => $query->whereIn('siteId', (array)$siteId))
            ->groupBy('checkId')->pluck('total', 'checkId')->all();
        foreach (self::DUPLICATE_CHECKS as $id => $column) {
            $counts[$id] = DB::query()->fromSub($this->duplicateGroups($column, $siteId), 'dupes')->sum('total');
        }
        foreach ($this->canonicalReport() as $entry) {
            if ($siteId === null || in_array($entry['siteId'], (array)$siteId, true)) {
                $counts[$entry['checkId']] = ($counts[$entry['checkId']] ?? 0) + 1;
            }
        }
        $counts = array_filter(array_map('intval', $counts));
        $known = array_intersect_key($counts, Catalog::all());
        uksort($known, static fn(string $a, string $b): int => self::rank($a) <=> self::rank($b));

        return $known;
    }

    public function checkCanonical(string $canonical, ?RedirectStore $store = null): ?Finding
    {
        $redirects = app(Redirects::class);
        $store ??= $redirects->isServing() ? $redirects->store() : new RedirectSnapshot([]);

        return CanonicalTarget::check($canonical, Redirects::siteUrls(), $store, app(RedirectChecks::class)->answers(...));
    }

    public function canonicalReport(): array
    {
        $pages = [];
        $rows = DB::table('livehandseo_findings')->where('checkId','canonical.elsewhere')
            ->orderBy('siteId')->orderBy('elementId')->cursor();
        foreach ($rows as $record) {
            $row = (array)$record;
            $data = is_string($row['payload']) ? json_decode($row['payload'], true) : $row['payload'];
            $canonical = is_array($data) ? ($data['canonical'] ?? null) : null;
            if (is_string($canonical) && $canonical !== '') {
                $pages[] = [(int)$row['elementId'], (int)$row['siteId'], $canonical];
            }
        }
        if ($pages === []) {
            return [];
        }

        // Every redirect and every page the canonical URLs name, loaded
        // in a few queries rather than a few per URL.
        $store = new RedirectSnapshot(app(Redirects::class)->isServing()
            ? DB::table('livehandseo_redirects')->where('enabled', true)->orderBy('id')->get()->map(fn ($row) => (array)$row)->all() : []);
        $paths = [];
        foreach ($pages as [, , $canonical]) {
            $path = parse_url($canonical, PHP_URL_PATH);
            if (is_string($path)) {
                $paths[$path] = true;
            }
        }
        $store->preloadPages(array_map('strval', array_keys($paths)));

        $byUrl = [];
        $report = [];
        foreach ($pages as [$elementId, $siteId, $canonical]) {
            if (!array_key_exists($canonical, $byUrl)) {
                $byUrl[$canonical] = $this->checkCanonical($canonical, $store);
            }
            $finding = $byUrl[$canonical];
            if ($finding !== null) {
                $report[] = ['elementId' => $elementId, 'siteId' => $siteId, 'checkId' => $finding->id, 'data' => $finding->data];
            }
        }

        return $report;
    }

    private function sharingCount(string $column, string $key, int $siteId, ?int $exceptElementId): int
    {
        return DB::table(Pages::TABLE)->where([$column => $key, 'siteId' => $siteId, 'indexable' => true])
            ->when($exceptElementId, fn ($q) => $q->where('elementId', '<>', $exceptElementId))->count();
    }

    public function duplicateGroups(string $column, int|array|null $siteId): Builder
    {
        return DB::table(Pages::TABLE)->select($column, 'siteId')->selectRaw('COUNT(*) as total')
            ->where('indexable', true)->whereNotNull($column)
            ->when($siteId, fn ($q) => $q->whereIn('siteId', (array)$siteId))
            ->groupBy($column, 'siteId')->havingRaw('COUNT(*) > 1');
    }

    public function pageIdsQuery(string $check, int $siteId): Builder
    {
        if (isset(self::DUPLICATE_CHECKS[$check])) {
            return $this->duplicates(self::DUPLICATE_CHECKS[$check], $siteId)->select('p.elementId');
        }

        return DB::table('livehandseo_findings')->select('elementId')->where(['siteId' => $siteId, 'checkId' => $check]);
    }

    private function duplicates(string $column, int|array|null $siteId): Builder
    {
        return DB::table(Pages::TABLE.' as p')
            ->joinSub($this->duplicateGroups($column, $siteId), 'dupes', fn ($join) =>
                $join->on('dupes.'.$column, '=', 'p.'.$column)->on('dupes.siteId', '=', 'p.siteId'))
            ->where('p.indexable', true);
    }

    public function checkedCount(int|array|null $siteId = null): int
    {
        return DB::table(Pages::TABLE)->when($siteId, fn ($q) => $q->whereIn('siteId', (array)$siteId))->count();
    }

    public function pages(string $checkId, int|array|null $siteId, int $offset, int $limit): array
    {
        if (in_array($checkId, self::CANONICAL_CHECKS, true)) {
            $rows = array_values(array_filter(
                $this->canonicalReport(),
                static fn(array $entry): bool => $entry['checkId'] === $checkId && ($siteId === null || in_array($entry['siteId'], (array)$siteId, true)),
            ));
            $rows = array_map(static fn(array $entry): array => ['elementId' => $entry['elementId'], 'siteId' => $entry['siteId'], 'data' => $entry['data']], $rows);

            return ['total' => count($rows), 'rows' => $limit === 0 ? [] : array_slice($rows, $offset, $limit)];
        }

        if (isset(self::DUPLICATE_CHECKS[$checkId])) {
            $column = self::DUPLICATE_CHECKS[$checkId];
            $query = $this->duplicates($column, $siteId)
                ->select('p.elementId', 'p.siteId', 'p.document', 'dupes.total as count')
                ->orderByDesc('dupes.total')->orderBy('p.'.$column)->orderBy('p.elementId');
            $total = (int)$query->count();
            if ($limit === 0) {
                return ['total' => $total, 'rows' => []];
            }
            $field = $checkId === 'title.duplicate' ? 'title' : 'description';
            $rows = array_map(static function(array $row) use ($field): array {
                $document = Pages::decode($row['document']);

                return [
                    'elementId' => (int)$row['elementId'],
                    'siteId' => (int)$row['siteId'],
                    'data' => ['count' => (int)$row['count'] - 1, 'value' => is_array($document) ? (string)($document[$field] ?? '') : ''],
                ];
            }, $query->offset($offset)->limit($limit)->get()->map(fn ($row) => (array)$row)->all());

            return ['total' => $total, 'rows' => $rows];
        }

        $query = DB::table('livehandseo_findings')->select('elementId', 'siteId', 'payload')
            ->where('checkId', $checkId)->when($siteId, fn ($q) => $q->whereIn('siteId', (array)$siteId))
            ->orderBy('siteId')->orderBy('elementId');
        $total = (int)$query->count();
        if ($limit === 0) {
            return ['total' => $total, 'rows' => []];
        }
        $rows = array_map(static function(array $row): array {
            $data = is_string($row['payload']) ? json_decode($row['payload'], true) : $row['payload'];

            return ['elementId' => (int)$row['elementId'], 'siteId' => (int)$row['siteId'], 'data' => is_array($data) ? $data : []];
        }, $query->offset($offset)->limit($limit)->get()->map(fn ($row) => (array)$row)->all());

        return ['total' => $total, 'rows' => $rows];
    }

    public function forPages(array $elementIds, int $siteId): array
    {
        if ($elementIds === []) {
            return [];
        }
        $out = [];
        $rows = DB::table('livehandseo_findings')->where('siteId', $siteId)
            ->whereIn('elementId', $elementIds)->get(['elementId', 'checkId']);
        foreach ($rows as $row) {
            $out[(int)$row->elementId][] = (string)$row->checkId;
        }
        foreach (self::DUPLICATE_CHECKS as $id => $column) {
            $ids = $this->duplicates($column, $siteId)->whereIn('p.elementId', $elementIds)->pluck('p.elementId');
            foreach ($ids as $elementId) {
                $out[(int)$elementId][] = $id;
            }
        }
        foreach ($out as $elementId => $checks) {
            $checks = array_values(array_intersect(array_unique($checks), array_keys(Catalog::all())));
            usort($checks, static fn(string $a, string $b): int => self::rank($a) <=> self::rank($b));
            $out[$elementId] = $checks;
        }

        return $out;
    }

    private static function sorted(array $findings): array
    {
        usort($findings, static fn(Finding $a, Finding $b): int => self::rank($a->id) <=> self::rank($b->id));

        return $findings;
    }

    /** Most serious first, then in the Catalog's order. */
    private static function rank(string $id): int
    {
        $ids = array_keys(Catalog::all());
        $position = array_search($id, $ids, true);

        return self::SEVERITY_ORDER[Catalog::get($id)['severity']->value] * 1000 + ($position === false ? 999 : $position);
    }
}
