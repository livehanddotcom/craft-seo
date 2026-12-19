<?php

namespace livehand\seo\services;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table as CraftTable;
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
use livehand\seo\Plugin;
use Throwable;
use yii\base\Component;
use yii\caching\TagDependency;
use yii\db\Expression;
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
 */
class Redirects extends Component
{
    /** Craft's URI for a site's home page. */
    private const HOME_URI = '__home__';

    /**
     * Old URIs read just before an element's URL may change, by
     * "{elementId}:{siteId}", compared after the change.
     *
     * @var array<string, string>
     */
    private array $pendingUris = [];

    /** Enabled pattern redirects, compiled once per request. */
    private ?PatternMatcher $patterns = null;

    private const PATTERNS_CACHE_KEY = 'livehand-seo:redirect-patterns';

    /** Dropped only when a redirect changes, not when a page is saved (unlike RedirectChecks::CACHE_TAG). */
    private const PATTERNS_TAG = 'livehand-seo:redirect-patterns';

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
        $this->recordHit($match);

        if ($match->isGone()) {
            $notFound->statusCode = 410;

            return;
        }

        $url = RedirectUrl::withQuery($this->absoluteUrl((string)$match->destination, (int)$site->id), $request->getQueryStringWithoutPath());
        $response = Craft::$app->getResponse();
        $response->getHeaders()->set('X-Redirect-By', Plugin::getInstance()->productName());
        $response->redirect($url, $match->statusCode);
        Craft::$app->end();
    }

    public function match(string $path, int $siteId): ?RedirectMatch
    {
        return RedirectResolver::resolve($path, (string)$siteId, $this->store());
    }

    /** The adapter side of the resolver: one indexed query per lookup. */
    public function store(): RedirectStore
    {
        return new class($this) implements RedirectStore {
            public function __construct(private readonly Redirects $redirects)
            {
            }

            public function find(string $path, ?string $siteId): ?Redirect
            {
                return $this->redirects->findExact($path, $siteId !== null ? (int)$siteId : null)
                    ?? $this->redirects->patterns()->find($path, $siteId);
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
                return Craft::$app->getElements()->getElementByUri($path, $siteId !== null ? (int)$siteId : null, true) !== null;
            }
        };
    }

    /**
     * The enabled exact-match redirect for an address: the site's own
     * before one for every site.
     */
    public function findExact(string $path, ?int $siteId, ?int $ignoreId = null): ?Redirect
    {
        $query = (new Query())
            ->from(Table::REDIRECTS)
            ->where(['sourceHash' => RedirectPath::hash($path), 'matchType' => MatchType::Exact->value, 'enabled' => true])
            ->andWhere(['or', ['siteId' => $siteId], ['siteId' => null]])
            ->orderBy([new Expression('CASE WHEN [[siteId]] IS NULL THEN 1 ELSE 0 END'), 'id' => SORT_ASC])
            ->limit(1);
        if ($ignoreId !== null) {
            $query->andWhere(['not', ['id' => $ignoreId]]);
        }
        $row = $query->one();

        return is_array($row) ? self::fromRow($row) : null;
    }

    /**
     * The enabled pattern redirects, in the order they're tried: highest
     * priority first, then oldest. Their rows are cached until a redirect
     * changes, so a 404 costs one cache read, not a query.
     */
    public function patterns(?int $ignoreId = null): PatternMatcher
    {
        if ($ignoreId === null && $this->patterns !== null) {
            return $this->patterns;
        }
        $plugin = Plugin::getInstance();
        if ($ignoreId === null && $plugin->hasFeature(Feature::PatternRedirects)) {
            // Compiled once until a redirect changes, not on every 404 (bot
            // probes hit thousands of addresses). The plugin version is in
            // the key: the matcher is cached as an object.
            $key = self::PATTERNS_CACHE_KEY . ':matcher:' . $plugin->getVersion();
            $cached = Craft::$app->getCache()->get($key);
            if ($cached instanceof PatternMatcher) {
                return $this->patterns = $cached;
            }
            $matcher = $this->buildPatterns(null);
            Craft::$app->getCache()->set($key, $matcher, 86400, new TagDependency(['tags' => [self::PATTERNS_TAG]]));

            return $this->patterns = $matcher;
        }
        $matcher = $this->buildPatterns($ignoreId);

        return $ignoreId === null ? $this->patterns = $matcher : $matcher;
    }

    private function buildPatterns(?int $ignoreId): PatternMatcher
    {
        $rows = [];
        if (Plugin::getInstance()->hasFeature(Feature::PatternRedirects)) {
            $cache = Craft::$app->getCache();
            $rows = $cache->get(self::PATTERNS_CACHE_KEY);
            if (!is_array($rows)) {
                $rows = self::patternQuery()->all();
                $cache->set(self::PATTERNS_CACHE_KEY, $rows, 86400, new TagDependency(['tags' => [self::PATTERNS_TAG]]));
            }
        }
        $redirects = [];
        foreach ($rows as $row) {
            if (is_array($row) && (int)$row['id'] !== $ignoreId && ($redirect = self::fromRow($row)) !== null) {
                $redirects[] = $redirect;
            }
        }
        return new PatternMatcher($redirects);
    }

    /** Enabled pattern redirects, in the order they're tried. */
    public static function patternQuery(): Query
    {
        return (new Query())
            ->from(Table::REDIRECTS)
            ->where(['matchType' => [MatchType::Wildcard->value, MatchType::Regex->value], 'enabled' => true])
            ->orderBy(['priority' => SORT_DESC, 'id' => SORT_ASC]);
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
        $errors = RedirectValidator::validate($source, $destination, $statusCode, $siteId !== null ? (string)$siteId : null, $this->storeIgnoring($id), $matchType);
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

    /** Redirects changed: the cached patterns and the health report are out of date. */
    public function changed(): void
    {
        $this->patterns = null;
        TagDependency::invalidate(Craft::$app->getCache(), self::PATTERNS_TAG);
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
            $query->andWhere(['or', ['like', 'r.source', mb_strtolower($search)], ['like', 'r.destination', $search]]);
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

    /**
     * Before an element is saved or its URI updated: remember the URI it
     * had, if its page was live there.
     */
    public function beforeUriChange(ElementInterface $element): void
    {
        if (!self::tracks($element)) {
            return;
        }
        $row = (new Query())
            ->select(['es.uri'])
            ->from(['es' => CraftTable::ELEMENTS_SITES])
            ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[es.elementId]]')
            ->where(['es.elementId' => $element->id, 'es.siteId' => $element->siteId, 'es.enabled' => true, 'e.enabled' => true])
            ->one();
        $uri = is_array($row) ? (string)$row['uri'] : '';
        if ($uri !== '' && $uri !== self::HOME_URI) {
            $this->pendingUris["{$element->id}:{$element->siteId}"] = $uri;
        }
    }

    /**
     * After the save or URI update: if the URI changed, redirect the old
     * address to the element. The new address drops automatic redirects
     * from it, since a page lives there now.
     */
    public function afterUriChange(ElementInterface $element): void
    {
        if (!self::tracks($element)) {
            return;
        }
        $key = "{$element->id}:{$element->siteId}";
        $old = $this->pendingUris[$key] ?? null;
        unset($this->pendingUris[$key]);
        $new = (string)$element->uri;
        if ($old === null || $new === $old || $new === '') {
            return;
        }

        $siteId = (int)$element->siteId;
        $elementId = (int)$element->id;
        $display = $new === self::HOME_URI ? '' : $new;

        // A page answers at the new address now.
        if ($new !== self::HOME_URI) {
            Db::delete(Table::REDIRECTS, [
                'and',
                ['sourceHash' => RedirectPath::hash($new), 'siteId' => $siteId, 'matchType' => MatchType::Exact->value],
                ['not', ['elementId' => null]],
            ]);
        }
        // Keep the CP list showing where this page's older addresses lead.
        Db::update(Table::REDIRECTS, ['destination' => $display], ['elementId' => $elementId, 'siteId' => $siteId]);

        $existing = (new Query())
            ->select(['id', 'elementId'])
            ->from(Table::REDIRECTS)
            ->where(['sourceHash' => RedirectPath::hash($old), 'siteId' => $siteId, 'matchType' => MatchType::Exact->value])
            ->one();
        if (is_array($existing)) {
            // A redirect someone made by hand wins; an automatic one moves to this page.
            if ($existing['elementId'] !== null) {
                Db::update(Table::REDIRECTS, ['elementId' => $elementId, 'destination' => $display, 'enabled' => true], ['id' => $existing['id']]);
            }

            return;
        }

        Db::insert(Table::REDIRECTS, [
            'siteId' => $siteId,
            'sourceHash' => RedirectPath::hash($old),
            'source' => RedirectPath::normalize($old),
            'destination' => $display,
            'statusCode' => 301,
            'matchType' => MatchType::Exact->value,
            'elementId' => $elementId,
            'enabled' => true,
        ]);
        Plugin::getInstance()->getNotFoundLog()->forget([$old], $siteId);
    }

    // Helpers ----------------------------------------------------------------

    private function recordHit(RedirectMatch $match): void
    {
        $id = $match->redirect->id;
        $request = Craft::$app->getRequest();
        if ($id === null || ($request instanceof Request && HttpTransport::isOwnCheck($request->getUserAgent()))) {
            // The Doctor checking a redirect isn't someone using it.
            return;
        }
        try {
            Db::update(Table::REDIRECTS, [
                'hitCount' => new Expression('[[hitCount]] + 1'),
                'lastHitAt' => Db::prepareDateForDb(new DateTime()),
            ], ['id' => (int)$id], [], false);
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

    /** A store that leaves out the redirect being edited, for loop checks. */
    private function storeIgnoring(?int $id): RedirectStore
    {
        if ($id === null) {
            return $this->store();
        }

        return new class($this, $this->store(), $id) implements RedirectStore {
            public function __construct(
                private readonly Redirects $redirects,
                private readonly RedirectStore $inner,
                private readonly int $ignoreId,
            ) {
            }

            public function find(string $path, ?string $siteId): ?Redirect
            {
                return $this->redirects->findExact($path, $siteId !== null ? (int)$siteId : null, $this->ignoreId)
                    ?? $this->redirects->patterns($this->ignoreId)->find($path, $siteId);
            }

            public function elementUrl(string $elementId, ?string $siteId): ?string
            {
                return $this->inner->elementUrl($elementId, $siteId);
            }

            public function hasPage(string $path, ?string $siteId): bool
            {
                return $this->inner->hasPage($path, $siteId);
            }
        };
    }

    private static function tracks(ElementInterface $element): bool
    {
        if (!$element instanceof Element || $element->id === null || $element->siteId === null
            || !$element::hasUris() || ElementHelper::isDraftOrRevision($element) || !$element->getIsCanonical()) {
            return false;
        }
        $plugin = Plugin::getInstance();

        return $plugin->getSettings()->autoRedirects && $plugin->hasFeature(Feature::Redirects);
    }

    /**
     * An automatic redirect whose page was deleted for good keeps the last
     * address the page had (the element ID is cleared), so it still leads
     * there. Rows that can't be used are skipped, never thrown on.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): ?Redirect
    {
        $statusCode = (int)$row['statusCode'];
        $elementId = $row['elementId'] !== null ? (string)$row['elementId'] : null;
        $destination = null;
        if ($elementId !== null) {
            // Automatic: the page's last address, which the resolver uses only
            // while the page isn't live ("" was the home page: not followed).
            $destination = $row['destination'] !== null ? (string)$row['destination'] : null;
        } elseif ($row['destination'] !== null) {
            // "" is the home page (where the deleted page had last moved to).
            $destination = (string)$row['destination'] !== '' ? (string)$row['destination'] : '/';
        }
        $matchType = MatchType::tryFrom((string)$row['matchType']);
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
