<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Http\ResponseHeaders;
use CraftCms\Cms\Route\MatchedElement;
use CraftCms\Cms\Site\Sites;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use LiveHand\Seo\Background\Maintenance;
use LiveHand\Seo\Cp\AiTraffic;
use LiveHand\Seo\Engine\Analytics\AiReferrer;
use LiveHand\Seo\Engine\NotFound\CrawlerDetector;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Redirects\Redirects;
use Symfony\Component\HttpFoundation\Response;

/**
 * Everything the plugin does with a finished response. This runs for every visitor,
 * so it only makes cheap checks. The classes behind them load when there's work for them.
 */
final class Responses
{
    public function handle(RequestHandled $event): void
    {
        // Craft strips the site prefix on a replacement request. The event still has the original.
        $request = request();
        $response = $event->response;
        FailSafe::run(static function () use ($event, $request, $response): void {
            if ($request->attributes->get('livehand.uncacheable')) {
                ResponseHeaders::preventCaching($response);
            }
            if ($request->isCpRequest()) {
                if ($event->request->user()) {
                    Later::run('livehand-seo:maintenance', static fn () => app(Maintenance::class)->catchUp());
                }
                return;
            }
            if (!in_array($request->method(), ['GET', 'HEAD'], true) || $request->isActionRequest()) {
                return;
            }
            // Before the site's own headers: those of its template say something about the page.
            $made = $request->attributes->get('livehand.made');
            if ($made) {
                FailSafe::run(static fn () => Visits::see($request, $response, ...$made));
            }
            foreach (Rules::hasRobots() ? Rules::robots()->headerValues($request->getRequestUri()) : [] as $value) {
                $response->headers->set('X-Robots-Tag', $value, false);
            }
            if ($request->isPreview()) {
                return;
            }
            // Whatever happens to the first, count the visit.
            FailSafe::run(static fn () => match ($response->getStatusCode()) {
                200 => self::offerMarkdown($request, $response),
                400 => app(Redirects::class)->toUtf8($event->request, $response),
                404 => self::answer($event->request, $request, $response),
                default => null,
            });
            self::count($request, $response);
        });
    }

    /** Give the page as Markdown to those who prefer it. */
    private static function offerMarkdown(Request $request, Response $response): void
    {
        $page = MatchedElement::get();
        if (!$page instanceof Entry || !Plugin::settings()->markdownAcceptHeader || !Rules::hasMarkdown() || !Pages::isPublic($page)) {
            return;
        }
        $response->setVary('Accept', false);
        if (stripos((string)$request->headers->get('Accept'), 'markdown') !== false
            && $request->prefers(['text/html', 'text/markdown']) === 'text/markdown') {
            self::giveMarkdown($request, $response, Views::markdown($page));
        }
    }

    /** Craft has nothing at this address. Its own files, templates and routes always win. */
    private static function answer(Request $original, Request $request, Response $response): void
    {
        if (str_ends_with(strtolower(rtrim($request->getPathInfo(), '/')), '.md')) {
            $page = FailSafe::run(static fn () => app(Files::class)->markdown(app(Sites::class)->getCurrentSite(), $request->decodedPath()));
            if ($page) {
                self::giveMarkdown($request, $response, $page);
                // Search results show the page itself. Its own address never gets this.
                $response->headers->set('X-Robots-Tag', 'noindex', false);
            }
        }
        if ($response->getStatusCode() === 404) {
            app(Redirects::class)->answer($original, $request, $response);
            Visits::miss($request, $response);
        }
    }

    /** @param ?array{string, string} $page The text and the page's canonical URL */
    private static function giveMarkdown(Request $request, Response $response, ?array $page): void
    {
        if ($page) {
            self::replace($request, $response, 'text/markdown', $page[0]);
            $response->headers->set('Link', "<$page[1]>; rel=\"canonical\"");
        }
    }

    private static function replace(Request $request, Response $response, string $type, string $text): void
    {
        $response->setStatusCode(200);
        $response->setContent($request->isMethod('HEAD') ? '' : $text);
        $response->headers->remove('Content-Length');
        $response->headers->set('Content-Type', "$type; charset=UTF-8");
        // Whatever the page allowed. Those who come back only get a 304 while the text is the same.
        $response->headers->set('Cache-Control', 'no-cache, private');
        $response->setEtag(md5($text))->isNotModified($request);
    }

    /** Count crawlers, and people who come from an AI assistant. Nearly every visitor is neither. */
    private static function count(Request $request, Response $response): void
    {
        if (!Plugin::settings()->aiTraffic || !Feature::BotAnalytics->enabled()) {
            return;
        }
        $bot = CrawlerDetector::detect($request->userAgent());
        $source = $bot === null && $response->isSuccessful() ? self::assistant($request) : null;
        // Bots which only say that they are one aren't counted.
        if ($bot === CrawlerDetector::OTHER || ($bot === null && $source === null)) {
            return;
        }
        // Laravel does this after it has sent the response, which can still change until then.
        app()->terminating(static fn () => FailSafe::run(static fn () =>
            app(AiTraffic::class)->count($request, $response->getStatusCode(), $bot, $source)));
    }

    /** The AI assistant which sent this person here. Most come from another page of the site. */
    private static function assistant(Request $request): ?string
    {
        $campaign = $request->query('utm_source');
        $referrer = $request->headers->get('referer');
        if (!is_string($campaign)) {
            if ($referrer === null || str_contains($referrer, '://'.$request->getHttpHost().'/')) {
                return null;
            }
            $campaign = null;
        }

        return AiReferrer::detect($referrer, $campaign);
    }
}
