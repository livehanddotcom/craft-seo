<?php

declare(strict_types=1);

namespace LiveHand\Seo\Redirects;

use LiveHand\Seo\Cp\Text;
use LiveHand\Seo\Feature;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Http\ResponseHeaders;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Url;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LiveHand\Seo\Engine\Redirect\MatchType;
use LiveHand\Seo\Engine\Redirect\PatternMatcher;
use LiveHand\Seo\Engine\Redirect\Redirect;
use LiveHand\Seo\Engine\Redirect\RedirectMatch;
use LiveHand\Seo\Engine\Redirect\RedirectPath;
use LiveHand\Seo\Engine\Redirect\RedirectResolver;
use LiveHand\Seo\Engine\Redirect\RedirectStore;
use LiveHand\Seo\Engine\Redirect\RedirectUrl;
use LiveHand\Seo\Engine\Redirect\RedirectValidator;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Publishing\FailSafe;
use LiveHand\Seo\Publishing\Pages;
use Symfony\Component\HttpFoundation\Response;

final class Redirects
{
    /** In the user agent of the plugin's own requests */
    public const OWN_CHECK = 'LiveHandSEO-Doctor/';
    private const HOME_URI = '__home__';
    /** What it takes to follow one */
    private const COLUMNS = ['id', 'siteId', 'source', 'destination', 'statusCode', 'matchType', 'priority', 'elementId'];
    private ?PatternMatcher $patterns = null;

    public function isServing(): bool
    {
        return Feature::Redirects->enabled() && Plugin::settings()->redirectsEnabled;
    }

    /**
     * Turn a 404 into a redirect, or log it.
     *
     * @param Request $request Without the site's prefix, which $original still has
     */
    public function answer(Request $original, Request $request, Response $response): void
    {
        $path = $request->path();
        $siteId = (int)app(Sites::class)->getCurrentSite()->id;
        $match = $this->isServing() ? FailSafe::run(fn () => $this->match($path, $siteId)) : null;
        if (!$match) {
            app(NotFoundLog::class)->watch($original, $response, $path, $siteId);
            return;
        }
        // The site's 404 template can have allowed it, and nothing would clear a cache when this redirect changes.
        ResponseHeaders::preventCaching($response);
        if ($match->isGone()) {
            $response->setStatusCode(410);
            // The original error template received 404. Let Craft choose
            // its Gone template and pass the correct status to Twig.
            if (!$request->isMethod('HEAD')) {
                $gone = app(\Illuminate\Contracts\Debug\ExceptionHandler::class)
                    ->render($request, new \Symfony\Component\HttpKernel\Exception\GoneHttpException())->prepare($request);
                if ($gone->getStatusCode() === 410 && is_string($gone->getContent())) {
                    $response->headers->remove('Content-Length');
                    $response->headers->set('Content-Type', $gone->headers->get('Content-Type'));
                    $response->setContent($gone->getContent());
                }
            }
        } else {
            self::send($request, $response, $this->absoluteUrl((string)$match->destination, $siteId), $match->statusCode);
        }
        if (!self::ownCheck($request->userAgent())) {
            // Every redirect on the way is in use.
            self::rows()->whereIn('id', array_map(static fn (Redirect $step) => (int)$step->id, $match->chain))
                ->increment('hitCount', 1, ['lastHitAt' => now()->utc()]);
        }
    }

    /**
     * Links to an old site can have %E9 for é. Laravel only takes UTF-8 and refuses them, before Craft or a
     * redirect sees the address. The same address in UTF-8 works like any other.
     */
    public function toUtf8(Request $request, Response $response): void
    {
        $path = rawurldecode($request->getPathInfo());
        if (mb_check_encoding($path, 'UTF-8') || !$this->isServing()) {
            return;
        }
        $parts = explode('/', mb_convert_encoding($path, 'UTF-8', 'Windows-1252'));
        self::send($request, $response, $request->getSchemeAndHttpHost().$request->getBaseUrl().implode('/', array_map(rawurlencode(...), $parts)), 301);
    }

    private static function send(Request $request, Response $response, string $url, int $status): void
    {
        $name = Plugin::settings()->cpName;
        $response->headers->set('X-Redirect-By', $name === '' || $name === 'LiveHand' ? 'LiveHand SEO' : $name);
        $response->headers->set('Location', RedirectUrl::withQuery($url, (string)$request->server->get('QUERY_STRING', '')));
        $response->headers->remove('Content-Length');
        $response->setContent('');
        $response->setStatusCode($status);
    }

    /** The plugin's own site check isn't a visitor. Its visits aren't logged or counted. */
    public static function ownCheck(?string $agent): bool
    {
        return str_contains((string)$agent, self::OWN_CHECK);
    }

    private static function rows(): Builder
    {
        return DB::table('livehandseo_redirects');
    }

    public function match(string $path, int $siteId): ?RedirectMatch
    {
        return RedirectResolver::resolve($path, (string)$siteId, $this->store());
    }

    /**
     * The adapter side of the resolver: one indexed query for each step.
     *
     * @param ?int $ignoreId Leave this redirect out, to check what somebody wants to change it to
     */
    public function store(?int $ignoreId = null): RedirectStore
    {
        return new class($this, $ignoreId) implements RedirectStore {
            public function __construct(private readonly Redirects $redirects, private readonly ?int $ignoreId)
            {
            }

            public function find(string $path, ?string $siteId): ?Redirect
            {
                return $this->redirects->find($path, $siteId, $this->ignoreId);
            }

            public function elementUrl(string $elementId, ?string $siteId): ?string
            {
                $type = app(Elements::class)->getElementTypeById((int)$elementId);
                // It can belong to a plugin which isn't installed any more.
                $element = $type !== null && is_subclass_of($type, ElementInterface::class)
                    ? $type::find()->id((int)$elementId)->siteId($siteId !== null ? (int)$siteId : null)->one() : null;

                return $element?->getUrl();
            }

            public function hasPage(string $path, ?string $siteId): bool
            {
                return self::pages($path, $siteId)->exists();
            }

            public function pageStays(string $path, ?string $siteId): bool
            {
                return self::pages($path, $siteId)->whereNull('n.expiryDate')->exists();
            }

            public function pathOf(string $url, ?string $siteId): ?string
            {
                return Redirects::pathOf($url, $siteId, Redirects::siteUrls());
            }

            private static function pages(string $path, ?string $siteId): Builder
            {
                return Pages::at([$path])->where('s.siteId', (int)($siteId ?? app(Sites::class)->getCurrentSite()->id));
            }
        };
    }

    /** @return array<int, string> The base URLs of the sites which visitors can open, by site ID, where it's a full URL */
    public static function siteUrls(): array
    {
        return app(Sites::class)->getAllSites(false)->where('hasUrls', true)
            ->mapWithKeys(static fn (Site $site) => [(int)$site->id => (string)$site->getBaseUrl()])
            ->filter(RedirectPath::isAbsolute(...))->all();
    }

    /**
     * See RedirectStore::pathOf()
     *
     * @param array<int, string> $sites
     */
    public static function pathOf(string $url, ?string $siteId, array $sites): ?string
    {
        $siteId ??= count($sites) === 1 ? (string)array_key_first($sites) : null;
        $located = RedirectUrl::locate($url, $sites);

        return $located !== null && $located[0] === $siteId ? $located[1] : null;
    }

    /**
     * The enabled redirect for an address. One from exactly that address comes before
     * a pattern, and in both cases the site's own before one for every site.
     */
    public function find(string $path, ?string $siteId, ?int $ignoreId = null): ?Redirect
    {
        $query = self::exact($path, $siteId);
        $hasPatterns = Feature::PatternRedirects->enabled();
        $patterns = $ignoreId === null ? $this->patterns : null;
        if ($patterns === null && $hasPatterns) {
            // One query for both. Most addresses without a page have no redirect at all.
            $query->unionAll(self::enabledPatterns());
        }
        $rows = $others = [];
        foreach ($query->get() as $row) {
            if ((int)$row->id === $ignoreId) {
                continue;
            }
            if ($row->matchType === MatchType::Exact->value) {
                $rows[] = (array)$row;
            } else {
                $others[] = (array)$row;
            }
        }
        if ($hasPatterns) {
            $patterns ??= self::matcher($others);
            if ($ignoreId === null) {
                $this->patterns = $patterns;
            }
        }

        return self::firstOf($rows) ?? ($hasPatterns ? $patterns->find($path, $siteId) : null);
    }

    private static function exact(string $path, ?string $siteId): Builder
    {
        return self::rows()->select(self::COLUMNS)
            ->where(['sourceHash' => RedirectPath::hash($path), 'matchType' => MatchType::Exact->value, 'enabled' => true])
            ->where(fn ($q) => $q->where('siteId', $siteId)->orWhereNull('siteId'));
    }

    /** @param list<array<string, mixed>> $rows Exact redirects from one address */
    private static function firstOf(array $rows): ?Redirect
    {
        usort($rows, static fn (array $a, array $b): int => [$a['siteId'] === null, (int)$a['id']] <=> [$b['siteId'] === null, (int)$b['id']]);

        return $rows ? self::fromRow($rows[0]) : null;
    }

    private static function enabledPatterns(): Builder
    {
        return self::rows()->select(self::COLUMNS)
            ->whereIn('matchType', [MatchType::Wildcard->value, MatchType::Regex->value])->where('enabled', true);
    }

    public function patterns(): PatternMatcher
    {
        if (!Feature::PatternRedirects->enabled()) {
            return self::matcher([]);
        }

        return $this->patterns ??= self::matcher(self::enabledPatterns()->get()->map(static fn (object $row) => (array)$row)->all());
    }

    /** @param list<array<string, mixed>> $rows Pattern redirects. They're tried by priority, then the oldest first. */
    public static function matcher(array $rows): PatternMatcher
    {
        usort($rows, static fn (array $a, array $b): int => [(int)$b['priority'], (int)$a['id']] <=> [(int)$a['priority'], (int)$b['id']]);

        return new PatternMatcher(array_filter(array_map(self::fromRow(...), $rows)));
    }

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

        if ($matchType !== MatchType::Exact && !Feature::PatternRedirects->enabled()) {
            return ['matchType' => Text::t('Pattern redirects aren’t included in this edition.')];
        }
        $errors = RedirectValidator::validate($source, $destination, $statusCode, $siteId !== null ? (string)$siteId : null, $this->store($id), $matchType);
        if (!isset($errors['source']) && $this->duplicateExists($source, $siteId, $id, $matchType)) {
            $errors['source'] = $matchType === MatchType::Exact
                ? 'There’s already a redirect from this address.'
                : 'There’s already a redirect with this pattern.';
        }
        if ($errors !== []) {
            return array_map(static fn(string $message): string => Text::t($message), $errors);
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
            self::rows()->where('id', $id)->update($row + ['dateUpdated' => now()->utc()]);
        } else {
            self::insert($row);
        }
        $this->changed();
        if ($row['enabled']) {
            $log = app(NotFoundLog::class);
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
        $deleted = self::rows()->where('id', $id)->delete() > 0;
        $this->changed();

        return $deleted;
    }

    /** Redirects changed, so what was made of them is out of date. */
    public function changed(): void
    {
        $this->patterns = null;
        app(RedirectChecks::class)->invalidate();
    }

    /** @return array<string, mixed>|null */
    public function getRow(int $id): ?array
    {
        $row = self::rows()->find($id);
        return $row ? (array)$row : null;
    }

    private static function insert(array $row): void
    {
        self::rows()->insert($row + ['uid' => (string)Str::uuid(), 'dateCreated' => now()->utc(), 'dateUpdated' => now()->utc()]);
    }

    public function list(?int $siteId, string $search, int $limit, int $offset, ?ElementInterface $leadingTo = null, ?array $ids = null): array
    {
        $query = self::rows();
        if ($ids !== null) {
            $query->whereIn('id', $ids);
        }
        if ($leadingTo !== null) {
            $uri = (string)$leadingTo->uri;
            $destinations = [$uri === self::HOME_URI ? '' : $uri, $leadingTo->getUrl()];
            $siteId = (int)$leadingTo->siteId;
            $query->where(fn ($q) => $q->where('elementId', $leadingTo->getCanonicalId() ?? $leadingTo->id)
                ->orWhere(fn ($q) => $q->whereNull('elementId')->where('statusCode', '<>', 410)->whereIn('destination', $destinations)));
        }
        if ($siteId !== null) {
            $query->where(fn ($q) => $q->where('siteId', $siteId)->orWhereNull('siteId'));
        }
        if (trim($search) !== '') {
            Text::find($query, ['source', 'destination'], $search);
        }
        $total = $query->count();
        $rows = $query->orderByDesc('dateCreated')->orderByDesc('id')->limit($limit)->offset($offset)->get()
            ->map(static fn ($row) => (array)$row)->all();

        return compact('total', 'rows');
    }

    public function inContext(ElementInterface $element, int $limit = 5): array
    {
        $listed = $this->list(null, '', $limit, 0, $element);
        $uri = (string)$element->uri;
        $shadow = $uri !== '' && $uri !== self::HOME_URI
            ? self::firstOf(self::exact($uri, (string)$element->siteId)->get()->map(static fn (object $row) => (array)$row)->all()) : null;

        return $listed + ['shadowed' => $shadow?->id ? $this->getRow((int)$shadow->id) : null];
    }

    /**
     * Send visitors of a page's old address to its new one, wherever it goes from there.
     * If the page can't be opened at an address, that keeps leading to whichever page had it before.
     *
     * @param object{uri: string, isLive: bool} $from
     * @param object{uri: string, isLive: bool} $to
     */
    public function moved(int $elementId, int $siteId, object $from, object $to): void
    {
        [$old, $new] = [$from->uri, $to->uri];
        // Craft ignores capitals, so an address which only has other ones still leads there.
        if ($old === '' || $old === self::HOME_URI || $new === '' || RedirectPath::hash($new) === RedirectPath::hash($old)) {
            return;
        }
        $display = $new === self::HOME_URI ? '' : $new;
        $exact = ['siteId' => $siteId, 'matchType' => MatchType::Exact->value];
        if ($new !== self::HOME_URI) {
            self::rows()->where($exact)->where('sourceHash', RedirectPath::hash($new))->whereNotNull('elementId')
                ->when(!$to->isLive, static fn (Builder $query) => $query->where('elementId', $elementId))->delete();
        }
        self::rows()->where(['elementId' => $elementId, 'siteId' => $siteId])
            ->update(['destination' => $display, 'dateUpdated' => now()->utc()]);
        $existing = self::rows()->where($exact)->where('sourceHash', RedirectPath::hash($old))->first();
        if ($existing) {
            // Never replace a redirect somebody made.
            if ($existing->elementId !== null && $from->isLive) {
                self::rows()->where('id', $existing->id)->update(['elementId' => $elementId,
                    'destination' => $display, 'enabled' => true, 'dateUpdated' => now()->utc()]);
            }
            return;
        }
        self::insert([
            'siteId' => $siteId,
            'sourceHash' => RedirectPath::hash($old),
            'source' => RedirectPath::normalize($old),
            'destination' => $display,
            'statusCode' => 301,
            'matchType' => MatchType::Exact->value,
            'elementId' => $elementId,
            'enabled' => true,
        ]);
    }

    /**
     * The old addresses which lead to a page as long as visitors can open it.
     *
     * @param list<int> $siteIds
     * @return array<int,list<string>> By site ID
     */
    public function oldAddresses(int $elementId, array $siteIds): array
    {
        return self::rows()->where(['elementId' => $elementId, 'enabled' => true])->whereIn('siteId', $siteIds)
            ->get(['siteId', 'source'])->mapToGroups(static fn (object $row) => [(int)$row->siteId => $row->source])->toArray();
    }

    // Helpers ----------------------------------------------------------------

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

        return RedirectUrl::withQuery(Url::siteUrl(ltrim($destination, '/'), null, null, $siteId), $query) . $fragment;
    }

    private function duplicateExists(string $source, ?int $siteId, ?int $ignoreId, MatchType $matchType = MatchType::Exact): bool
    {
        return self::rows()->where(['sourceHash' => self::storedSource($source, $matchType)['sourceHash'],
            'siteId' => $siteId, 'matchType' => $matchType->value])
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '<>', $ignoreId))->exists();
    }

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
