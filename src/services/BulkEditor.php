<?php

namespace livehand\seo\services;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\User;
use craft\models\Site;
use livehand\seo\db\Table;
use livehand\seo\engine\Bulk\SeoValuesCsv;
use livehand\seo\engine\Subject\Overrides;
use livehand\seo\Feature;
use livehand\seo\fields\SeoField;
use livehand\seo\helpers\FindingText;
use livehand\seo\jobs\SaveSeoValues;
use livehand\seo\Plugin;
use livehand\seo\sources\PageSources;
use Throwable;
use yii\base\Component;

/**
 * The bulk SEO editor: many pages' SEO titles and descriptions at once,
 * in a grid or through a spreadsheet.
 *
 * It lists the pages LiveHand SEO has tags for (live pages with a URL) in
 * one site, and writes what's typed into each page's SEO field, saving the
 * page as the person editing, so permissions, revisions and the usual
 * refresh of its tags all apply. A blank value means "use the default".
 */
class BulkEditor extends Component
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

    public function isAvailable(): bool
    {
        return Plugin::getInstance()->hasFeature(Feature::BulkEditor);
    }

    /**
     * What the pages can be narrowed to: sections, category groups and
     * product types with pages in the site, and whether their field
     * layouts have an SEO field to write to.
     *
     * @return list<array{key: string, label: string, kind: string, hasField: bool}>
     */
    public function sources(Site $site): array
    {
        $sources = [];
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            $settings = $section->getSiteSettings()[$site->id] ?? null;
            if ($settings === null || !$settings->hasUrls) {
                continue;
            }
            $hasField = false;
            foreach ($section->getEntryTypes() as $type) {
                $hasField = $hasField || self::layoutHasField($type->getFieldLayout());
            }
            $sources[] = ['key' => 'section:' . $section->handle, 'label' => $section->name, 'kind' => Craft::t('livehand-seo', 'Section'), 'hasField' => $hasField];
        }
        foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
            $settings = $group->getSiteSettings()[$site->id] ?? null;
            if ($settings === null || !$settings->hasUrls) {
                continue;
            }
            $sources[] = ['key' => 'group:' . $group->handle, 'label' => $group->name, 'kind' => Craft::t('livehand-seo', 'Category group'), 'hasField' => self::layoutHasField($group->getFieldLayout())];
        }
        foreach (PageSources::active() as $source) {
            foreach ($source->groups() as $group) {
                $sources[] = ['key' => $source->kind() . ':' . $group->handle, 'label' => $group->name, 'kind' => Craft::t('livehand-seo', $source->groupLabel()), 'hasField' => self::layoutHasField($source->fieldLayout($group))];
            }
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
        $ids = array_map('intval', $query->offset((max(1, $page) - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE)->column());
        $found = $this->elements($ids, (int)$site->id);
        $viewable = $this->viewable($found, $user);

        return ['rows' => $this->present($site, $viewable, $user), 'total' => $total, 'hidden' => count($found) - count($viewable)];
    }

    /** Every page that matches and the person can view, as CSV: see SeoValuesCsv. */
    public function exportCsv(Site $site, array $filters, ?User $user): string
    {
        $ids = array_map('intval', $this->query($site, $filters)->limit(self::MAX_EXPORT)->column());
        $rows = (function() use ($ids, $site, $user): \Generator {
            $documents = Plugin::getInstance()->getDocuments();
            foreach (array_chunk($ids, 200) as $chunk) {
                $elements = $this->viewable($this->elements($chunk, (int)$site->id), $user);
                $stored = $documents->documents(array_values($elements));
                foreach ($elements as $element) {
                    $overrides = $this->overrides($element);
                    $document = $stored["{$element->id}:{$element->siteId}"] ?? null;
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
        $sites = Craft::$app->getSites();
        $rows = [];
        foreach ($read['rows'] as $row) {
            $rowSite = $row->site === '' ? $site : $sites->getSiteByHandle($row->site);
            if ($rowSite === null) {
                $skipped[] = ['line' => $row->line, 'message' => Craft::t('livehand-seo', 'No site with the handle “{handle}”.', ['handle' => $row->site])];
            } elseif ((int)$rowSite->id !== (int)$site->id) {
                $skipped[] = ['line' => $row->line, 'message' => Craft::t('livehand-seo', 'For another site ({handle}): import it from that site.', ['handle' => $row->site])];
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
                $problem = $element === null ? Craft::t('livehand-seo', 'No page with ID {id} in this site.', ['id' => $id]) : $this->whyNotEditable($element, $user);
                $problem ??= $this->valueError($row->title) ?? $this->valueError($row->description);
                if ($problem !== null) {
                    $skipped[] = ['line' => $row->line, 'message' => $problem];
                    continue;
                }
                /** @var Element $element */
                $before = $this->overrides($element) ?? new Overrides();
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
        $elementsService = Craft::$app->getElements();
        foreach (array_chunk(array_keys($changes), 100, true) as $chunk) {
            $elements = $this->elements(array_map('intval', $chunk), (int)$site->id);
            foreach ($chunk as $id) {
                $id = (int)$id;
                $change = $changes[$id];
                $element = $elements[$id] ?? null;
                $title = array_key_exists('title', $change) ? (string)$change['title'] : null;
                $description = array_key_exists('description', $change) ? (string)$change['description'] : null;
                $problem = $element === null ? Craft::t('livehand-seo', 'No page with ID {id} in this site.', ['id' => $id]) : $this->whyNotEditable($element, $user);
                $problem ??= $this->valueError($title) ?? $this->valueError($description);
                if ($problem !== null) {
                    $result['errors'][$id] = $problem;
                    continue;
                }
                /** @var Element $element */
                $handle = (string)$this->fieldHandle($element);
                $after = self::changed($this->overrides($element) ?? new Overrides(), $title, $description);
                if ($after === null) {
                    $result['unchanged']++;
                    continue;
                }
                $element->setFieldValue($handle, $after);
                if ($element instanceof Entry) {
                    $element->setRevisionNotes(Craft::t('livehand-seo', 'SEO title and description changed in the bulk SEO editor.'));
                }
                // Only what essentials need is validated: other fields haven't
                // changed, and an unrelated required field mustn't block this.
                $element->setScenario(Element::SCENARIO_ESSENTIALS);
                try {
                    if ($elementsService->saveElement($element)) {
                        $result['saved']++;
                    } else {
                        $result['errors'][$id] = implode(' ', $element->getFirstErrors()) ?: Craft::t('livehand-seo', 'Couldn’t save the page.');
                    }
                } catch (Throwable $e) {
                    Craft::warning("Bulk SEO editor couldn’t save element {$id}: " . $e->getMessage(), __METHOD__);
                    $result['errors'][$id] = Craft::t('livehand-seo', 'Couldn’t save the page.');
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
        Craft::$app->getQueue()->push(new SaveSeoValues(['siteId' => (int)$site->id, 'userId' => (int)$user->id, 'changes' => $values]));

        return null;
    }

    // Internals ---------------------------------------------------------------

    /**
     * The IDs of the pages that match, in a site, by title.
     *
     * @param array{source?: string|null, issue?: string|null, search?: string|null} $filters
     */
    private function query(Site $site, array $filters): Query
    {
        $query = (new Query())
            ->select(['d.elementId'])
            ->from(['d' => Table::DOCUMENTS])
            ->innerJoin(['es' => CraftTable::ELEMENTS_SITES], '[[es.elementId]] = [[d.elementId]] AND [[es.siteId]] = [[d.siteId]]')
            // Not pages in the trash, whose tags are kept in case they're restored.
            ->innerJoin(['el' => CraftTable::ELEMENTS], '[[el.id]] = [[d.elementId]]')
            ->where(['d.siteId' => $site->id, 'el.dateDeleted' => null, 'el.draftId' => null, 'el.revisionId' => null])
            ->orderBy(['es.title' => SORT_ASC, 'd.elementId' => SORT_ASC]);

        $source = (string)($filters['source'] ?? '');
        if ($source !== '') {
            [$kind, $handle] = array_pad(explode(':', $source, 2), 2, '');
            match ($kind) {
                'section' => $query->innerJoin(['e' => CraftTable::ENTRIES], '[[e.id]] = [[d.elementId]]')
                    ->andWhere(['e.sectionId' => Craft::$app->getEntries()->getSectionByHandle($handle)->id ?? 0]),
                'group' => $query->innerJoin(['c' => CraftTable::CATEGORIES], '[[c.id]] = [[d.elementId]]')
                    ->andWhere(['c.groupId' => Craft::$app->getCategories()->getGroupByHandle($handle)->id ?? 0]),
                default => ($pageSource = PageSources::byKind($kind)) !== null
                    ? $pageSource->restrictIds($query, '[[d.elementId]]', $pageSource->groupByHandle($handle))
                    : $query->andWhere('0 = 1'),
            };
        }

        $issue = (string)($filters['issue'] ?? '');
        if ($issue !== '') {
            $checks = $issue === self::ANY_ISSUE ? self::ISSUES : (in_array($issue, self::ISSUES, true) ? [$issue] : []);
            // Subqueries the database filters by, rather than lists of IDs.
            $conditions = [];
            foreach ($checks as $check) {
                $ids = Plugin::getInstance()->getFindings()->pageIdsQuery($check, (int)$site->id);
                if ($ids !== null) {
                    $conditions[] = ['in', 'd.elementId', $ids];
                }
            }
            $query->andWhere($conditions === [] ? '0 = 1' : ['or', ...$conditions]);
        }

        $search = trim((string)($filters['search'] ?? ''));
        if ($search !== '') {
            $like = Craft::$app->getDb()->getIsPgsql() ? 'ilike' : 'like';
            $query->andWhere(['or', [$like, 'es.title', $search], [$like, 'es.uri', $search]]);
        }

        return $query;
    }

    /**
     * Elements in a site by ID, any type, in a query per type.
     *
     * @param list<int> $ids
     * @return array<int, ElementInterface> by ID, in the order given
     */
    private function elements(array $ids, int $siteId): array
    {
        if ($ids === []) {
            return [];
        }
        $found = [];
        foreach (Craft::$app->getElements()->getElementTypesByIds($ids) as $type) {
            /** @var class-string<ElementInterface> $type */
            $query = $type::find()->id($ids)->siteId($siteId)->status(null);
            foreach ($query->all() as $element) {
                $found[(int)$element->id] = $element;
            }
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
     * @param array<int, ElementInterface> $elements
     * @return list<array<string, mixed>>
     */
    private function present(Site $site, array $elements, ?User $user): array
    {
        $plugin = Plugin::getInstance();
        $documents = $plugin->getDocuments();
        $stored = $documents->documents(array_values($elements));
        $issues = $plugin->getFindings()->forPages(array_keys($elements), (int)$site->id);
        // Pages with their own SEO title or description also show their
        // defaults, resolved: only those are eager-loaded for it.
        $toResolve = [];
        foreach ($elements as $element) {
            $overrides = $this->overrides($element);
            if ($element instanceof Element && $overrides !== null && ($overrides->title !== null || $overrides->description !== null)) {
                $toResolve[$element::class][] = $element;
            }
        }
        foreach ($toResolve as $type => $typeElements) {
            try {
                Craft::$app->getElements()->eagerLoadElements($type, $typeElements, $documents->eagerLoadPaths($type));
            } catch (Throwable $e) {
                Craft::warning("Couldn’t eager-load the bulk editor’s pages: {$e->getMessage()}", __METHOD__);
            }
        }
        $rows = [];
        foreach ($elements as $id => $element) {
            $overrides = $this->overrides($element);
            $served = $stored["{$element->id}:{$element->siteId}"] ?? null;
            // Without an SEO title or description, what's served is the default.
            $defaults = $served;
            if ($element instanceof Element && $overrides !== null && ($overrides->title !== null || $overrides->description !== null)) {
                try {
                    $defaults = $documents->defaultsDocument($element);
                } catch (Throwable $e) {
                    Craft::warning("Couldn’t resolve the defaults of element {$id}: " . $e->getMessage(), __METHOD__);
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
     * @param array<int, ElementInterface> $elements
     * @return array<int, ElementInterface>
     */
    private function viewable(array $elements, ?User $user): array
    {
        if ($user === null) {
            return [];
        }
        $service = Craft::$app->getElements();

        return array_filter($elements, static fn(ElementInterface $element): bool => $service->canView($element, $user));
    }

    /** Why a page's SEO can't be changed here, or null if it can. */
    private function whyNotEditable(ElementInterface $element, ?User $user): ?string
    {
        if ($user === null || !Craft::$app->getElements()->canView($element, $user)) {
            return Craft::t('livehand-seo', 'You can’t edit this page.');
        }
        if ($this->fieldHandle($element) === null) {
            return Craft::t('livehand-seo', 'Its field layout has no SEO field. Add one to set a title or description for this page.');
        }
        if ($user === null || !Craft::$app->getElements()->canSave($element, $user)) {
            return Craft::t('livehand-seo', 'You can’t edit this page.');
        }

        return null;
    }

    private function valueError(?string $value): ?string
    {
        return $value !== null && mb_strlen($value) > self::MAX_LENGTH
            ? Craft::t('livehand-seo', 'Longer than {max} characters.', ['max' => self::MAX_LENGTH])
            : null;
    }

    private function fieldHandle(ElementInterface $element): ?string
    {
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if ($field instanceof SeoField) {
                return $field->handle;
            }
        }

        return null;
    }

    private function overrides(ElementInterface $element): ?Overrides
    {
        $handle = $this->fieldHandle($element);
        $value = $handle !== null ? $element->getFieldValue($handle) : null;

        return $value instanceof Overrides ? $value : ($handle !== null ? new Overrides() : null);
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

    private static function layoutHasField(?\craft\models\FieldLayout $layout): bool
    {
        foreach ($layout?->getCustomFields() ?? [] as $field) {
            if ($field instanceof SeoField) {
                return true;
            }
        }

        return false;
    }

    private static function kindLabel(ElementInterface $element): string
    {
        return match (true) {
            $element instanceof Entry => (string)$element->getSection()?->name,
            $element instanceof Category => $element->getGroup()->name,
            $element instanceof Element && ($group = PageSources::groupOf($element)) !== null => $group->name,
            default => $element::displayName(),
        };
    }
}
