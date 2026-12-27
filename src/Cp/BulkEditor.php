<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Database\Query\Builder;
use LiveHand\Seo\Engine\Bulk\SeoValuesCsv;
use LiveHand\Seo\Engine\Subject\Overrides;
use LiveHand\Seo\Publishing\Documents;
use LiveHand\Seo\Publishing\FieldPath;
use LiveHand\Seo\Publishing\Later;
use LiveHand\Seo\Publishing\Pages;
use LiveHand\Seo\Publishing\Views;
use Throwable;

final class BulkEditor
{
    public const PAGE_SIZE = 50;

    /** The issues a title or description fixes, which the editor filters by. */
    public const ISSUES = ['title.missing', 'title.duplicate', 'title.too-long', 'description.missing', 'description.duplicate', 'description.too-long'];

    /** The filter value for pages with any of those issues. */
    public const ANY_ISSUE = 'any';

    /** Longest title or description accepted, in characters: far past what search results show. */
    public const MAX_LENGTH = 1000;

    /** Most pages one CSV export lists. */
    public const MAX_EXPORT = SeoValuesCsv::MAX_ROWS;

    /** Changes saved in the request; more go to the queue. */
    public const SAVE_NOW = 50;

    public function sources(Site $site): array
    {
        $sources = [];
        foreach (app(\CraftCms\Cms\Section\Sections::class)->getAllSections() as $section) {
            $settings = $section->getSiteSettings()[$site->id] ?? null;
            if ($settings === null || !$settings->hasUrls) {
                continue;
            }
            $hasField = false;
            foreach ($section->getEntryTypes() as $type) {
                $hasField = $hasField || FieldPath::seo($type->getFieldLayout()->getCustomFields()) !== null;
            }
            $sources[] = ['key' => 'section:' . $section->handle, 'label' => Text::name($section->name), 'kind' => Text::t('Section'), 'hasField' => $hasField];
        }
        return $sources;
    }

    /**
     * One page of the pages that match, as the grid shows them. Pages the
     * person can't view are left out, and counted in "hidden".
     *
     * @param array{source?: string|null, issue?: string|null, search?: string|null} $filters
     * @return array{rows: list<array<string, mixed>>, total: int, hidden: int}
     */
    public function page(Site $site, array $filters, int $page, ?User $user): array
    {
        $query = $this->query($site, $filters);
        $total = (int)$query->count();
        $ids = array_map('intval', $query->offset((max(1, $page) - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE)->pluck('p.elementId')->all());
        $found = $this->elements($ids, (int)$site->id);
        $viewable = $this->viewable($found, $user);

        return ['rows' => $this->present($site, $viewable, $user), 'total' => $total, 'hidden' => count($found) - count($viewable)];
    }

    /** Every page that matches and the person can view, as CSV: see SeoValuesCsv. */
    public function exportCsv(Site $site, array $filters, ?User $user): string
    {
        $ids = array_map('intval', $this->query($site, $filters)->limit(self::MAX_EXPORT)->pluck('p.elementId')->all());
        $rows = (function() use ($ids, $site, $user): \Generator {
            foreach (array_chunk($ids, 200) as $chunk) {
                $elements = $this->viewable($this->elements($chunk, (int)$site->id), $user);
                $served = Views::documents(array_filter($elements, Pages::isPublic(...)));
                foreach ($elements as $element) {
                    $overrides = FieldPath::overrides($element);
                    $document = $served[$element->id] ?? null;
                    yield [
                        'id' => (int)$element->id,
                        'site' => $site->handle,
                        'url' => $element->getUrl(),
                        'pageTitle' => (string)$element,
                        'seoTitle' => $overrides?->title,
                        'seoDescription' => $overrides?->description,
                        'servedTitle' => $document?->title,
                        'servedDescription' => $document?->description,
                    ];
                }
            }
        })();

        return SeoValuesCsv::write($rows);
    }

    /**
     * What importing a file would change in a site: each page whose SEO
     * title or description differs, and why other rows are left out.
     *
     * @return array{changes: list<array{elementId: int, title: string, url: string|null, before: array{title: string|null, description: string|null}, after: array{title: string|null, description: string|null}, set: array{title?: string, description?: string}}>, unchanged: int, skipped: list<array{line: int, message: string}>}
     */
    public function planImport(Site $site, string $csv, ?User $user): array
    {
        $read = SeoValuesCsv::read($csv);
        $skipped = $read['errors'];
        $sites = app(\CraftCms\Cms\Site\Sites::class);
        $rows = [];
        foreach ($read['rows'] as $row) {
            $rowSite = $row->site === '' ? $site : $sites->getSiteByHandle($row->site);
            if ($rowSite === null) {
                $skipped[] = ['line' => $row->line, 'message' => Text::t('No site with the handle “{handle}”.', ['handle' => $row->site])];
            } elseif ((int)$rowSite->id !== (int)$site->id) {
                $skipped[] = ['line' => $row->line, 'message' => Text::t('For another site ({handle}): import it from that site.', ['handle' => $row->site])];
            } else {
                $rows[$row->elementId] = $row;
            }
        }

        $changes = [];
        $unchanged = 0;
        foreach (array_chunk(array_keys($rows), 200) as $chunk) {
            $elements = $this->elements($chunk, (int)$site->id);
            foreach ($chunk as $id) {
                $row = $rows[$id];
                $element = $elements[$id] ?? null;
                $problem = $element === null ? Text::t('No page with ID {id} in this site.', ['id' => $id]) : $this->whyNotEditable($element, $user);
                $problem ??= $this->valueError($row->title) ?? $this->valueError($row->description);
                if ($problem !== null) {
                    $skipped[] = ['line' => $row->line, 'message' => $problem];
                    continue;
                }
                $before = FieldPath::overrides($element) ?? new Overrides();
                $after = self::changed($before, $row->title, $row->description);
                if ($after === null) {
                    $unchanged++;
                    continue;
                }
                $changes[] = [
                    'elementId' => $id,
                    'title' => (string)$element,
                    'url' => $element->getUrl(),
                    'before' => ['title' => $before->title, 'description' => $before->description],
                    'after' => ['title' => $after->title, 'description' => $after->description],
                    // What to save: only the columns the file has.
                    'set' => array_filter(['title' => $row->title, 'description' => $row->description], static fn(?string $v): bool => $v !== null),
                ];
            }
        }
        usort($skipped, static fn(array $a, array $b): int => $a['line'] <=> $b['line']);

        return ['changes' => $changes, 'unchanged' => $unchanged, 'skipped' => $skipped];
    }

    /**
     * Writes SEO titles and descriptions to pages in a site and saves them,
     * as the given person. A key left out of a change leaves that value
     * alone; null or '' means "use the default".
     *
     * @param array<int, array{title?: string|null, description?: string|null}> $changes by element ID
     * @return array{saved: int, unchanged: int, errors: array<int, string>}
     */
    public function save(Site $site, array $changes, ?User $user): array
    {
        $result = ['saved' => 0, 'unchanged' => 0, 'errors' => []];
        $elementsService = app(Elements::class);
        foreach (array_chunk(array_keys($changes), 100, true) as $chunk) {
            $elements = $this->elements(array_map('intval', $chunk), (int)$site->id);
            foreach ($chunk as $id) {
                $id = (int)$id;
                $change = $changes[$id];
                $element = $elements[$id] ?? null;
                $title = array_key_exists('title', $change) ? (string)$change['title'] : null;
                $description = array_key_exists('description', $change) ? (string)$change['description'] : null;
                $problem = $element === null ? Text::t('No page with ID {id} in this site.', ['id' => $id]) : $this->whyNotEditable($element, $user);
                $problem ??= $this->valueError($title) ?? $this->valueError($description);
                if ($problem !== null) {
                    $result['errors'][$id] = $problem;
                    continue;
                }
                $after = self::changed(FieldPath::overrides($element) ?? new Overrides(), $title, $description);
                if ($after === null) {
                    $result['unchanged']++;
                    continue;
                }
                FieldPath::set($element, (string)self::seoField($element), $after);
                if ($element instanceof Entry) {
                    $element->setRevisionNotes(Text::t('SEO title and description changed in the bulk SEO editor.'));
                }
                // Only what essentials need is validated: other fields haven't
                // changed, and an unrelated required field mustn't block this.
                $element->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
                try {
                    if ($elementsService->saveElement($element)) {
                        $result['saved']++;
                    } else {
                        $result['errors'][$id] = collect($element->errors())->flatten()->implode(' ') ?: Text::t('Couldn’t save the page.');
                    }
                } catch (Throwable $e) {
                    logger()->warning("Bulk SEO editor couldn’t save element {$id}: " . $e->getMessage());
                    $result['errors'][$id] = Text::t('Couldn’t save the page.');
                }
            }
        }

        return $result;
    }

    /**
     * Saves what a planned import changes: in this request for a few
     * pages, otherwise in the queue. Returns the request's result, or null
     * when queued.
     *
     * @param list<array{elementId: int, set: array{title?: string, description?: string}}> $changes
     * @return array{saved: int, unchanged: int, errors: array<int, string>}|null
     */
    public function applyImport(Site $site, array $changes, User $user): ?array
    {
        $values = [];
        foreach ($changes as $change) {
            $values[$change['elementId']] = $change['set'];
        }
        if (count($values) <= self::SAVE_NOW) {
            return $this->save($site, $values, $user);
        }
        Later::dispatch('livehand-seo:bulk-import', new SaveSeoValues((int)$site->id, (int)$user->id, $values));

        return null;
    }

    // Internals ---------------------------------------------------------------

    /**
     * The IDs of the pages that match, in a site, by title.
     *
     * @param array{source?: string|null, issue?: string|null, search?: string|null} $filters
     */
    private function query(Site $site, array $filters): Builder
    {
        $query = Pages::live((int)$site->id)->orderBy('s.title')->orderBy('p.elementId');

        if ($source = $filters['source'] ?? null) {
            [$kind, $handle] = array_pad(explode(':', $source, 2), 2, '');
            $section = $kind === 'section' ? app(\CraftCms\Cms\Section\Sections::class)->getSectionByHandle($handle) : null;
            $query->where('n.sectionId', $section->id ?? 0);
        }
        if ($issue = $filters['issue'] ?? null) {
            $checks = $issue === self::ANY_ISSUE ? self::ISSUES : [$issue];
            $query->where(function ($q) use ($site, $checks) {
                foreach ($checks as $check) {
                    $q->orWhereIn('p.elementId', app(Findings::class)->pageIdsQuery($check, $site->id));
                }
            });
        }
        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            Text::find($query, ['s.title', 's.uri'], $search);
        }

        return $query;
    }

    /** @return array<int, Entry> */
    private function elements(array $ids, int $siteId): array
    {
        if (!$ids) {
            return [];
        }
        $found = [];
        foreach (Entry::find()->id($ids)->siteId($siteId)->status(null)->get() as $element) {
            $found[$element->id] = $element;
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($found[$id])) {
                $ordered[$id] = $found[$id];
            }
        }

        return $ordered;
    }

    /**
     * @param array<int, Entry> $elements
     * @return list<array<string, mixed>>
     */
    private function present(Site $site, array $elements, ?User $user): array
    {
        $documents = new Documents();
        $views = Views::documents(array_filter($elements, Pages::isPublic(...)));
        $issues = app(Findings::class)->forPages(array_keys($elements), (int)$site->id);
        $rows = [];
        foreach ($elements as $id => $element) {
            $overrides = FieldPath::overrides($element);
            $served = $views[$id] ?? null;
            // Without an SEO title or description, what's served is the default.
            $defaults = $served;
            if ($overrides !== null && ($overrides->title !== null || $overrides->description !== null)) {
                try {
                    $defaults = $documents->defaults($documents->page($element))->document;
                } catch (Throwable $e) {
                    logger()->warning("Couldn’t resolve the defaults of element {$id}: " . $e->getMessage());
                    $defaults = null;
                }
            }
            $rows[] = [
                'id' => $id,
                'title' => (string)$element,
                'url' => $element->getUrl(),
                'cpEditUrl' => $element->getCpEditUrl(),
                'status' => $element->getStatus(),
                'kind' => self::kindLabel($element),
                'whyNotEditable' => $this->whyNotEditable($element, $user),
                'seoTitle' => $overrides?->title,
                'seoDescription' => $overrides?->description,
                'defaultTitle' => $defaults?->title,
                'defaultDescription' => $defaults?->description,
                'servedTitle' => $served?->title,
                'servedDescription' => $served?->description,
                'issues' => array_map(static fn(string $check): array => [
                    'id' => $check,
                    'label' => FindingText::label($check),
                    'severity' => $severity = FindingText::presentCheck($check)['severity'],
                    'severityLabel' => FindingText::severity($severity),
                ], array_values(array_intersect($issues[$id] ?? [], self::ISSUES))),
            ];
        }

        return $rows;
    }

    /**
     * The elements the person can view.
     *
     * @param array<int, Entry> $elements
     * @return array<int, Entry>
     */
    private function viewable(array $elements, ?User $user): array
    {
        if ($user === null) {
            return [];
        }

        return array_filter($elements, static fn(Entry $element): bool => $element->canView($user));
    }

    /** Why a page's SEO can't be changed here, or null if it can. */
    private function whyNotEditable(Entry $element, ?User $user): ?string
    {
        if ($user === null || !$element->canView($user)) {
            return Text::t('You can’t edit this page.');
        }
        if (self::seoField($element) === null) {
            return Text::t('Its field layout has no SEO field. Add one to set a title or description for this page.');
        }
        if (!$element->canSave($user)) {
            return Text::t('You can’t edit this page.');
        }

        return null;
    }

    private function valueError(?string $value): ?string
    {
        return $value !== null && mb_strlen($value) > self::MAX_LENGTH
            ? Text::t('Longer than {max} characters.', ['max' => self::MAX_LENGTH])
            : null;
    }

    private static function seoField(Entry $element): ?string
    {
        return FieldPath::seo($element->getFieldLayout()?->getCustomFields());
    }

    /**
     * The field's new value with this title and description (null: leave
     * it; '' or blank: use the default), or null if nothing changes.
     */
    private static function changed(Overrides $current, ?string $title, ?string $description): ?Overrides
    {
        $values = $current->toArray();
        if ($title !== null) {
            // Titles are one line.
            $values['title'] = self::blankToNull(trim((string)preg_replace('/\s+/', ' ', $title)));
        }
        if ($description !== null) {
            $values['description'] = self::blankToNull(trim((string)preg_replace('/[ \t]*\R[ \t]*/', ' ', $description)));
        }
        $next = Overrides::fromArray($values);

        return $next->title === $current->title && $next->description === $current->description ? null : $next;
    }

    private static function blankToNull(string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    private static function kindLabel(Entry $element): string
    {
        return (string)$element->getSection()?->name;
    }
}
