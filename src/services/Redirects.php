<?php

namespace livehand\seo\services;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\UrlHelper;
use craft\web\Request;
use DateTime;
use livehand\seo\db\Table;
use livehand\seo\engine\Redirect\MatchType;
use livehand\seo\engine\Redirect\PatternMatcher;
use livehand\seo\engine\Redirect\Redirect;
use livehand\seo\engine\Redirect\RedirectMatch;
use livehand\seo\engine\Redirect\RedirectPath;
use livehand\seo\engine\Redirect\RedirectResolver;
use livehand\seo\engine\Redirect\RedirectStore;
use livehand\seo\engine\Redirect\RedirectUrl;
use livehand\seo\engine\Redirect\RedirectValidator;
use livehand\seo\Feature;
use livehand\seo\helpers\CraftRedirectRules;
use livehand\seo\helpers\HttpTransport;
use livehand\seo\helpers\LivePages;
use livehand\seo\Plugin;
use Throwable;
use WeakMap;
use yii\base\Component;
use yii\db\Expression;
use yii\log\Target;
use yii\web\HttpException;

/**
 * Redirects: made automatically when a page's URL changes, or by hand
 * under LiveHand → Redirects.
 *
 * They only apply to addresses no page answers. The lookup runs when Craft
 * is about to show a 404, so normal page views never pay for it, and a page
 * always beats a redirect. Automatic redirects point at their element, not
 * at an address, so they lead to wherever the page lives now; chains of
 * manual redirects are followed when served (see RedirectResolver).
 * Pattern redirects (wildcards and regular expressions) are tried only
 * when no exact redirect matches, in priority order.
 *
 * Redirects are content, not project config: editors manage them on the
 * live site, where admin changes are usually off.
 *
 * @phpstan-import-type Address from LivePages
 */
class Redirects extends Component
{
    /** Craft's URI for a site's home page. */
    private const HOME_URI = '__home__';

    /** What it takes to follow one. */
    private const COLUMNS = ['id', 'siteId', 'source', 'destination', 'statusCode', 'matchType', 'priority', 'elementId'];

    /**
     * The priority of automatic redirects (only patterns have a real one).
     * When a page is deleted for good, the database clears elementId. This
     * still tells its old addresses from redirects someone made by hand.
     */
    private const AUTOMATIC = -1;

    /**
     * Where pages were just before a save or a URI update, by site ID, to
     * compare after it.
     *
     * @var WeakMap<ElementInterface, array<int, Address>>
     */
    private WeakMap $before;

    /** Enabled pattern redirects, compiled once per request. */
    private ?PatternMatcher $patterns = null;

    public function init(): void
    {
        parent::init();
        $this->before = new WeakMap();
    }

    public function isServing(): bool
    {
        $plugin = Plugin::getInstance();

        return $plugin->getSettings()->redirectsEnabled && $plugin->hasFeature(Feature::Redirects);
    }

    // Serving ----------------------------------------------------------------

    /**
     * Called when Craft is about to show an error page. On a 404 for a site
     * page, sends the redirect (and ends the request), or turns the 404 into
     * a 410 for addresses marked gone. Craft ignores a replaced exception
     * here, so the status code is changed on the exception itself, as Craft
     * does for its own special cases.
     */
    public function handleException(Throwable $exception): void
    {
        $notFound = $exception instanceof HttpException ? $exception : $exception->getPrevious();
        if (!$notFound instanceof HttpException || $notFound->statusCode !== 404 || !$this->isServing()) {
            return;
        }

        $request = Craft::$app->getRequest();
        if (!$request instanceof Request || !$request->getIsSiteRequest() || $request->getIsActionRequest()
            || $request->getIsPreview() || !in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return;
        }
        // Craft's own config/redirects.php rules come next and win: they're the developer's.
        if (CraftRedirectRules::answersRequest()) {
            return;
        }

        $site = Craft::$app->getSites()->getCurrentSite();
        $match = $this->match($request->getPathInfo(), (int)$site->id);
        if ($match === null) {
            return;
        }
        $this->recordHits($match);

        if ($match->isGone()) {
            $notFound->statusCode = 410;
            self::keepGoneOutOfLog();

            return;
        }

        $url = RedirectUrl::withQuery($this->absoluteUrl((string)$match->destination, (int)$site->id), $request->getQueryStringWithoutPath());
        $response = Craft::$app->getResponse();
        $response->getHeaders()->set('X-Redirect-By', Plugin::getInstance()->productName());
        $response->redirect($url, $match->statusCode);
        Craft::$app->end();
    }

    /**
     * Craft doesn't log a 404, but it does log a 410, as an error with its
     * trace. A page that's gone on purpose is no more of an error, and
     * crawlers keep asking for it. So where 404s are left out, 410s are too.
     */
    private static function keepGoneOutOfLog(): void
    {
        foreach (Craft::$app->getLog()->targets as $target) {
            if ($target instanceof Target && in_array(HttpException::class . ':404', $target->except, true)) {
                $target->except[] = HttpException::class . ':410';
            }
        }
    }

    public function match(string $path, int $siteId): ?RedirectMatch
    {
        return RedirectResolver::resolve($path, (string)$siteId, $this->store());
    }

    /**
     * The adapter side of the resolver: one indexed query per lookup.
     *
     * @param int|null $ignoreId leave this redirect out, to check what someone wants to change it to
     */
    public function store(?int $ignoreId = null): RedirectStore
    {
        return new class($this, $ignoreId) implements RedirectStore {
            public function __construct(private readonly Redirects $redirects, private readonly ?int $ignoreId)
            {
            }

            public function find(string $path, ?string $siteId): ?Redirect
            {
                return $this->redirects->find($path, $siteId !== null ? (int)$siteId : null, $this->ignoreId);
            }

            public function elementUrl(string $elementId, ?string $siteId): ?string
            {
                $elements = Craft::$app->getElements();
                /** @var class-string<ElementInterface>|null $type */
                $type = $elements->getElementTypeById((int)$elementId);
                $element = $type !== null ? $type::find()->id((int)$elementId)->siteId($siteId !== null ? (int)$siteId : null)->one() : null;

                return $element?->getUrl();
            }

            public function hasPage(string $path, ?string $siteId): bool
            {
                return LivePages::at($path, $siteId !== null ? (int)$siteId : null) !== null;
            }

            public function pageStays(string $path, ?string $siteId): bool
            {
                $page = LivePages::at($path, $siteId !== null ? (int)$siteId : null);

                return $page !== null && !LivePages::expires($page);
            }

            public function pathOf(string $url, ?string $siteId): ?string
            {
                return Redirects::pathOf($url, $siteId, Findings::siteUrls());
            }
        };
    }

    /**
     * See RedirectStore::pathOf().
     *
     * @param array<int, string> $siteUrls each site's base URL
     */
    public static function pathOf(string $url, ?string $siteId, array $siteUrls): ?string
    {
        $siteId ??= count($siteUrls) === 1 ? (string)array_key_first($siteUrls) : null;
        $located = RedirectUrl::locate($url, $siteUrls);

        return $located !== null && $located[0] === $siteId ? $located[1] : null;
    }

    /**
     * The enabled redirect for an address. One from exactly that address
     * comes before a pattern, and in both cases the site's own before one
     * for every site.
     */
    public function find(string $path, ?int $siteId, ?int $ignoreId = null): ?Redirect
    {
        $query = (new Query())
            ->select(self::COLUMNS)
            ->from(Table::REDIRECTS)
            ->where(['sourceHash' => RedirectPath::hash($path), 'matchType' => MatchType::Exact->value, 'enabled' => true])
            ->andWhere(['or', ['siteId' => $siteId], ['siteId' => null]]);
        $hasPatterns = Plugin::getInstance()->hasFeature(Feature::PatternRedirects);
        $patterns = $ignoreId === null ? $this->patterns : null;
        if ($hasPatterns && $patterns === null) {
            // One query for both: most missing addresses have no redirect at all.
            $query->union(self::patternQuery(), true);
        }
        $exact = $others = [];
        foreach ($query->all() as $row) {
            if ((int)$row['id'] === $ignoreId) {
                continue;
            }
            if ($row['matchType'] === MatchType::Exact->value) {
                $exact[] = $row;
            } else {
                $others[] = $row;
            }
        }
        if ($patterns === null) {
            $patterns = self::matcher($others);
            if ($ignoreId === null) {
                $this->patterns = $patterns;
            }
        }
        usort($exact, static fn(array $a, array $b): int => [$a['siteId'] === null, (int)$a['id']] <=> [$b['siteId'] === null, (int)$b['id']]);

        return ($exact !== [] ? self::fromRow($exact[0]) : null) ?? $patterns->find($path, $siteId !== null ? (string)$siteId : null);
    }

    /** The enabled pattern redirects. */
    public function patterns(): PatternMatcher
    {
        return $this->patterns ??= self::matcher(Plugin::getInstance()->hasFeature(Feature::PatternRedirects) ? self::patternQuery()->all() : []);
    }

    private static function patternQuery(): Query
    {
        return (new Query())
            ->select(self::COLUMNS)
            ->from(Table::REDIRECTS)
            ->where(['matchType' => [MatchType::Wildcard->value, MatchType::Regex->value], 'enabled' => true]);
    }

    /**
     * Pattern redirects in the order they're tried: highest priority first,
     * then oldest.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function matcher(array $rows): PatternMatcher
    {
        usort($rows, static fn(array $a, array $b): int => [(int)$b['priority'], (int)$a['id']] <=> [(int)$a['priority'], (int)$b['id']]);

        return new PatternMatcher(array_values(array_filter(array_map(self::fromRow(...), $rows))));
    }

    /**
     * How a redirect's old address is stored: exact addresses normalized
     * (lowercase, no slashes at the ends), patterns as written, since
     * lowercasing a regular expression changes what it means.
     *
     * @return array{source: string, sourceHash: string}
     */
    public static function storedSource(string $source, MatchType $matchType): array
    {
        if ($matchType === MatchType::Exact) {
            return ['source' => RedirectPath::normalize($source), 'sourceHash' => RedirectPath::hash($source)];
        }
        $source = trim($source);

        return ['source' => $source, 'sourceHash' => sha1($source)];
    }

    // Managing ---------------------------------------------------------------

    /**
     * Validates and saves a redirect entered by hand.
     *
     * @param array{id?: int|null, siteId?: int|null, source?: string, destination?: string|null, statusCode?: int, enabled?: bool, matchType?: string, priority?: int} $values
     * @return array<string, string> errors by field; empty when saved
     */
    public function saveManual(array $values): array
    {
        $id = isset($values['id']) ? (int)$values['id'] : null;
        $siteId = isset($values['siteId']) ? (int)$values['siteId'] : null;
        $source = trim((string)($values['source'] ?? ''));
        $statusCode = (int)($values['statusCode'] ?? 301);
        $destination = $statusCode === 410 ? null : trim((string)($values['destination'] ?? ''));
        $matchType = MatchType::tryFrom((string)($values['matchType'] ?? MatchType::Exact->value)) ?? MatchType::Exact;

        if ($matchType !== MatchType::Exact && !Plugin::getInstance()->hasFeature(Feature::PatternRedirects)) {
            return ['matchType' => Craft::t('livehand-seo', 'Pattern redirects aren’t included in this edition.')];
        }
        $errors = RedirectValidator::validate($source, $destination, $statusCode, $siteId !== null ? (string)$siteId : null, $this->store($id), $matchType);
        if (!isset($errors['source']) && $this->duplicateExists($source, $siteId, $id, $matchType)) {
            $errors['source'] = $matchType === MatchType::Exact
                ? 'There’s already a redirect from this address.'
                : 'There’s already a redirect with this pattern.';
        }
        if ($errors !== []) {
            return array_map(static fn(string $message): string => Craft::t('livehand-seo', $message), $errors);
        }

        $row = self::storedSource($source, $matchType) + [
            'siteId' => $siteId,
            'destination' => $destination === null || RedirectPath::isAbsolute($destination) ? $destination : ltrim($destination, '/'),
            'statusCode' => $statusCode,
            'matchType' => $matchType->value,
            'priority' => $matchType === MatchType::Exact ? 0 : max(-1000, min(1000, (int)($values['priority'] ?? 0))),
            'elementId' => null,
            'enabled' => (bool)($values['enabled'] ?? true),
        ];
        if ($id !== null) {
            Db::update(Table::REDIRECTS, $row, ['id' => $id]);
        } else {
            Db::insert(Table::REDIRECTS, $row);
        }
        $this->changed();
        if ($row['enabled']) {
            $log = Plugin::getInstance()->getNotFoundLog();
            if ($matchType === MatchType::Exact) {
                $log->forget([$row['source']], $siteId);
            } else {
                $log->forgetAnsweredBy($this->patterns(), $siteId);
            }
        }

        return [];
    }

    public function delete(int $id): bool
    {
        $deleted = Db::delete(Table::REDIRECTS, ['id' => $id]) > 0;
        $this->changed();

        return $deleted;
    }

    /** Redirects changed: the compiled patterns and the health report are out of date. */
    public function changed(): void
    {
        $this->patterns = null;
        Plugin::getInstance()->getRedirectChecks()->invalidate();
    }

    /** @return array<string, mixed>|null */
    public function getRow(int $id): ?array
    {
        $row = (new Query())->from(Table::REDIRECTS)->where(['id' => $id])->one();

        return $row ?: null;
    }

    /**
     * One page of redirects for the CP list, newest first.
     *
     * @param list<int>|null $ids only these redirects (those with a health issue)
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function list(?int $siteId, string $search, int $limit, int $offset, ?ElementInterface $leadingTo = null, ?array $ids = null): array
    {
        $query = (new Query())->from(['r' => Table::REDIRECTS]);
        if ($ids !== null) {
            $query->andWhere(['r.id' => $ids === [] ? [0] : $ids]);
        }
        if ($leadingTo !== null) {
            $query->andWhere($this->leadingToCondition($leadingTo));
        } elseif ($siteId !== null) {
            $query->andWhere(['or', ['r.siteId' => $siteId], ['r.siteId' => null]]);
        }
        $search = trim($search);
        if ($search !== '') {
            // On PostgreSQL, LIKE tells capitals apart.
            $like = Craft::$app->getDb()->getIsPgsql() ? 'ilike' : 'like';
            $query->andWhere(['or', [$like, 'r.source', $search], [$like, 'r.destination', $search]]);
        }
        $total = (int)$query->count();
        /** @var list<array<string, mixed>> $rows */
        $rows = $query->orderBy(['r.dateCreated' => SORT_DESC, 'r.id' => SORT_DESC])->limit($limit)->offset($offset)->all();

        return ['rows' => $rows, 'total' => $total];
    }

    // In context: redirects that lead to a page -------------------------------

    /**
     * Redirects that lead to this element in its site: automatic ones that
     * follow it, and fixed ones whose destination is its address or URL.
     *
     * @return array<int|string, mixed> a query condition on the "r" alias
     */
    public function leadingToCondition(ElementInterface $element): array
    {
        $elementId = (int)($element->getCanonicalId() ?? $element->id);
        $siteId = (int)$element->siteId;
        $uri = (string)$element->uri;
        $destinations = [$uri === self::HOME_URI ? '' : $uri];
        $url = $element->getUrl();
        if ($url !== null) {
            $destinations[] = $url;
        }

        return ['and',
            ['or', ['r.siteId' => $siteId], ['r.siteId' => null]],
            ['or',
                ['r.elementId' => $elementId],
                ['and', ['r.elementId' => null], ['not', ['r.statusCode' => 410]], ['r.destination' => $destinations]],
            ],
        ];
    }

    /**
     * What the entry sidebar shows: the redirects leading to the page, and
     * a redirect from the page's own address, which can never be used while
     * the page is live there.
     *
     * @return array{total: int, rows: list<array<string, mixed>>, shadowed: array<string, mixed>|null}
     */
    public function inContext(ElementInterface $element, int $limit = 5): array
    {
        $listed = $this->list(null, '', $limit, 0, $element);
        $uri = (string)$element->uri;
        $shadowed = null;
        if ($uri !== '' && $uri !== self::HOME_URI) {
            $row = (new Query())
                ->from(Table::REDIRECTS)
                ->where(['sourceHash' => RedirectPath::hash($uri), 'matchType' => MatchType::Exact->value, 'enabled' => true])
                ->andWhere(['or', ['siteId' => $element->siteId], ['siteId' => null]])
                ->one();
            $shadowed = is_array($row) ? $row : null;
        }

        return ['total' => $listed['total'], 'rows' => $listed['rows'], 'shadowed' => $shadowed];
    }

    // Automatic redirects ----------------------------------------------------

    /** Before an element is saved or its URI updated: remember where it was. */
    public function beforeUriChange(ElementInterface $element): void
    {
        if (!$element instanceof Element || !self::tracks($element)) {
            return;
        }
        // Craft saves the other sites' versions as part of this one. By then
        // the page's dates and status can be new, so all sites are read first.
        $main = self::savedWith($element);
        if ($main === $element || !isset($this->before[$main])) {
            $this->before[$element] = LivePages::addresses($element);
        }
    }

    /**
     * After the save or URI update: if the URI changed, redirect the old
     * address to the element, wherever it goes from there. The new address
     * drops automatic redirects from it, since a page lives there now.
     */
    public function afterUriChange(ElementInterface $element): void
    {
        if (!$element instanceof Element || !self::tracks($element)) {
            return;
        }
        $siteId = (int)$element->siteId;
        $old = ($this->before[$element] ?? $this->before[self::savedWith($element)] ?? [])[$siteId] ?? null;
        unset($this->before[$element]);
        // Craft ignores capitals, so an address which only has other ones still leads there.
        if ($old === null || !$old['isKnown'] || $old['uri'] === self::HOME_URI
            || RedirectPath::hash($old['uri']) === RedirectPath::hash((string)$element->uri)) {
            return;
        }
        $new = LivePages::addresses($element, $siteId)[$siteId] ?? null;
        if ($new === null) {
            return;
        }

        $elementId = (int)$element->id;
        $display = $new['uri'] === self::HOME_URI ? '' : $new['uri'];
        $exact = ['siteId' => $siteId, 'matchType' => MatchType::Exact->value];

        // A page answers at the new address now. If visitors can't open it
        // yet, the address keeps leading to whichever page had it before.
        if ($new['uri'] !== self::HOME_URI) {
            Db::delete(Table::REDIRECTS, ['and', $exact, ['sourceHash' => RedirectPath::hash($new['uri'])], $new['isLive']
                ? ['or', ['not', ['elementId' => null]], ['priority' => self::AUTOMATIC]]
                : ['elementId' => $elementId],
            ]);
        }
        // Keep the CP list showing where this page's older addresses lead.
        Db::update(Table::REDIRECTS, ['destination' => $display], ['elementId' => $elementId, 'siteId' => $siteId]);

        $existing = (new Query())
            ->select(self::COLUMNS)
            ->from(Table::REDIRECTS)
            ->where($exact)
            ->andWhere(['sourceHash' => RedirectPath::hash($old['uri'])])
            ->one();
        if (is_array($existing)) {
            // A redirect someone made by hand wins; an automatic one moves
            // to this page, if it was this page visitors found there.
            if ($old['isLive'] && self::fromRow($existing)?->isAutomatic()) {
                Db::update(Table::REDIRECTS, ['elementId' => $elementId, 'priority' => self::AUTOMATIC, 'destination' => $display, 'enabled' => true], ['id' => $existing['id']]);
            }

            return;
        }

        Db::insert(Table::REDIRECTS, $exact + [
            'sourceHash' => RedirectPath::hash($old['uri']),
            'source' => RedirectPath::normalize($old['uri']),
            'destination' => $display,
            'statusCode' => 301,
            'priority' => self::AUTOMATIC,
            'elementId' => $elementId,
            'enabled' => true,
        ]);
        Plugin::getInstance()->getNotFoundLog()->forget([$old['uri']], $siteId);
    }

    /**
     * Marks the automatic redirects of earlier versions (see AUTOMATIC).
     * With Craft's garbage collection, long before their pages leave the trash.
     */
    public function markAutomatic(): void
    {
        Db::update(Table::REDIRECTS, ['priority' => self::AUTOMATIC], [
            'and',
            ['matchType' => MatchType::Exact->value, 'priority' => 0],
            ['not', ['elementId' => null]],
        ], [], false);
    }

    // Helpers ----------------------------------------------------------------

    /** The element whose save this one is part of: the same page in another site, or itself. */
    private static function savedWith(Element $element): Element
    {
        return $element->propagating && $element->propagatingFrom instanceof Element ? $element->propagatingFrom : $element;
    }

    /** Every redirect on the way is in use. */
    private function recordHits(RedirectMatch $match): void
    {
        $request = Craft::$app->getRequest();
        if ($request instanceof Request && HttpTransport::isOwnCheck($request->getUserAgent())) {
            // The Doctor checking a redirect isn't someone using it.
            return;
        }
        try {
            Db::update(Table::REDIRECTS, [
                'hitCount' => new Expression('[[hitCount]] + 1'),
                'lastHitAt' => Db::prepareDateForDb(new DateTime()),
            ], ['id' => array_map(static fn(Redirect $step): int => (int)$step->id, $match->chain)], [], false);
        } catch (Throwable $e) {
            // Counting is a nice-to-have; never fail the redirect over it.
            Craft::warning('Couldn’t count a redirect hit: ' . $e->getMessage(), __METHOD__);
        }
    }

    /** A destination as a full URL: paths are on the site's own address. */
    public function absoluteUrl(string $destination, int $siteId): string
    {
        if (RedirectPath::isAbsolute($destination)) {
            return $destination;
        }
        $query = '';
        $fragment = '';
        if (($hash = strpos($destination, '#')) !== false) {
            $fragment = substr($destination, $hash);
            $destination = substr($destination, 0, $hash);
        }
        if (($mark = strpos($destination, '?')) !== false) {
            $query = substr($destination, $mark + 1);
            $destination = substr($destination, 0, $mark);
        }

        return RedirectUrl::withQuery(UrlHelper::siteUrl(ltrim($destination, '/'), null, null, $siteId), $query) . $fragment;
    }

    private function duplicateExists(string $source, ?int $siteId, ?int $ignoreId, MatchType $matchType = MatchType::Exact): bool
    {
        $query = (new Query())
            ->from(Table::REDIRECTS)
            ->where(['sourceHash' => self::storedSource($source, $matchType)['sourceHash'], 'siteId' => $siteId, 'matchType' => $matchType->value]);
        if ($ignoreId !== null) {
            $query->andWhere(['not', ['id' => $ignoreId]]);
        }

        return $query->exists();
    }

    private static function tracks(Element $element): bool
    {
        if ($element->id === null || $element->siteId === null
            || !$element::hasUris() || ElementHelper::isDraftOrRevision($element) || !$element->getIsCanonical()) {
            return false;
        }
        $plugin = Plugin::getInstance();

        return $plugin->getSettings()->autoRedirects && $plugin->hasFeature(Feature::Redirects);
    }

    /**
     * Whether a redirect follows a page, also if that has been deleted for good.
     *
     * @param array<string, mixed> $row
     */
    public static function isAutomatic(array $row): bool
    {
        return $row['elementId'] !== null
            || ((string)$row['matchType'] === MatchType::Exact->value && (int)($row['priority'] ?? 0) === self::AUTOMATIC);
    }

    /**
     * Rows that can't be used are skipped, never thrown on.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): ?Redirect
    {
        $statusCode = (int)$row['statusCode'];
        $matchType = MatchType::tryFrom((string)$row['matchType']);
        $elementId = $row['elementId'] !== null ? (string)$row['elementId'] : null;
        if ($elementId === null && self::isAutomatic($row)) {
            // Its page was deleted for good. No element has this ID.
            $elementId = '0';
        }
        $destination = null;
        if ($elementId !== null) {
            // Automatic: the page's last address, which the resolver uses only
            // while the page isn't live ("" was the home page: not followed).
            $destination = $row['destination'] !== null ? (string)$row['destination'] : null;
        } elseif ($row['destination'] !== null) {
            // "" is the home page.
            $destination = (string)$row['destination'] !== '' ? (string)$row['destination'] : '/';
        }
        if ($matchType === null || (string)$row['source'] === ''
            || !in_array($statusCode, Redirect::STATUS_CODES, true)
            || ($statusCode !== 410 && $destination === null && $elementId === null)) {
            return null;
        }

        return new Redirect(
            (string)$row['id'],
            $row['siteId'] !== null ? (string)$row['siteId'] : null,
            (string)$row['source'],
            $destination,
            $statusCode,
            $matchType,
            $elementId,
        );
    }
}
