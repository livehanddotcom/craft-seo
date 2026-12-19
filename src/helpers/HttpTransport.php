<?php

namespace livehand\seo\helpers;

use Craft;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\TransferStats;
use livehand\seo\engine\Doctor\HttpResponse;
use livehand\seo\engine\Doctor\Transport;

/**
 * The Doctor's HTTP client: one GET, no redirects (the engine's
 * SafeFetcher follows them, checking each hop), no cookies, short
 * timeouts, and a size cap. Uses Craft's Guzzle settings, so a proxy set
 * in config/guzzle.php applies.
 */
final class HttpTransport implements Transport
{
    public const USER_AGENT = 'Mozilla/5.0 (compatible; LiveHandSEO-Doctor/1.0)';

    /**
     * Whether a request is the plugin's own site check: its visits aren't
     * visitors', so they aren't logged as 404s or counted as redirect use.
     */
    public static function isOwnCheck(?string $userAgent): bool
    {
        return $userAgent !== null && str_contains($userAgent, 'LiveHandSEO-Doctor/');
    }

    /** Bodies past this are cut: more than any crawler reads of a page. */
    public const MAX_BYTES = 5_000_000;

    private ?Client $client = null;

    public function get(string $url): HttpResponse
    {
        $seconds = null;
        try {
            $response = $this->client()->request('GET', $url, [
                'allow_redirects' => false,
                'http_errors' => false,
                'cookies' => false,
                'connect_timeout' => 5,
                'timeout' => 20,
                'headers' => [
                    'User-Agent' => self::USER_AGENT,
                    'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,text/plain;q=0.8,*/*;q=0.5',
                ],
                'on_stats' => static function(TransferStats $stats) use (&$seconds): void {
                    $start = $stats->getHandlerStat('starttransfer_time');
                    $seconds = is_numeric($start) && (float)$start > 0 ? (float)$start : $stats->getTransferTime();
                },
            ]);
        } catch (GuzzleException $e) {
            return HttpResponse::failed($url, $e->getMessage());
        }

        $headers = [];
        foreach ($response->getHeaders() as $name => $values) {
            $headers[strtolower((string)$name)] = array_values(array_map('strval', $values));
        }
        $body = substr((string)$response->getBody(), 0, self::MAX_BYTES);

        return new HttpResponse($url, $response->getStatusCode(), $headers, $body, $seconds);
    }

    private function client(): Client
    {
        return $this->client ??= Craft::createGuzzleClient();
    }
}
