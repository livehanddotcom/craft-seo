<?php

declare(strict_types=1);

namespace LiveHand\Seo\Background;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use LiveHand\Seo\Engine\Doctor\HttpResponse;
use LiveHand\Seo\Engine\Doctor\PublicAddress;
use LiveHand\Seo\Engine\Doctor\Transport;

/**
 * The Doctor's client for other sites (where a redirect leads): one GET,
 * no redirects, no cookies, short timeouts, and only to addresses on the
 * public internet. The host is looked up first; if any of its addresses
 * isn't public the request isn't made, and the connection is pinned to the
 * address that was checked, so a second lookup can't swap in another
 * (DNS rebinding). Only the start of the body is read.
 */
final class PublicTransport implements Transport
{
    /** Enough to tell an error page from a page; the rest isn't read. */
    public const MAX_BYTES = 65_536;

    /** @var (callable(string): list<string>)|null looks up a host's IP addresses (tests replace it) */
    private $resolver;

    private ?Client $client = null;

    /** @param (callable(string): list<string>)|null $resolver */
    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver;
    }

    public function get(string $url): HttpResponse
    {
        // A proxy would choose the destination itself. Skip this check
        // when the connection cannot be made directly to the approved IP.
        $config = \CraftCms\Cms\Cms::config();
        $guzzle = config('craft.guzzle', []);
        if (!extension_loaded('curl') || config('craft.general.httpProxy') || !is_array($guzzle) || !empty($guzzle['proxy'])) {
            return HttpResponse::failed($url, PublicAddress::REFUSED);
        }
        foreach (['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'] as $key) {
            if (getenv($key) || !empty($_SERVER[$key]) || !empty($_ENV[$key])) {
                return HttpResponse::failed($url, PublicAddress::REFUSED);
            }
        }
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = (string)($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return HttpResponse::failed($url, PublicAddress::REFUSED);
        }
        $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $bareHost = trim($host, '[]');
        $ips = filter_var($bareHost, FILTER_VALIDATE_IP) !== false ? [$bareHost] : ($this->resolver ?? self::lookUp(...))($bareHost);
        if ($ips === []) {
            return HttpResponse::failed($url, 'Could not resolve host: ' . $host);
        }
        foreach ($ips as $ip) {
            if (!PublicAddress::isPublic($ip)) {
                return HttpResponse::failed($url, PublicAddress::REFUSED);
            }
        }
        $pinned = str_contains($ips[0], ':') ? '[' . $ips[0] . ']' : $ips[0];

        return $this->request($url, $bareHost, $port, $pinned);
    }

    private function request(string $url, string $bareHost, int $port, string $pinned, float $timeout = 10): HttpResponse
    {
        $response = null;
        $body = '';
        $limited = false;
        // A short write stops cURL immediately, even for an unbounded body.
        $sink = FnStream::decorate(Utils::streamFor(), [
            'write' => static function (string $chunk) use (&$body, &$limited): int {
                $part = substr($chunk, 0, self::MAX_BYTES - strlen($body));
                $body .= $part;
                $limited = strlen($part) < strlen($chunk);

                return strlen($part);
            },
        ]);
        try {
            $this->client()->request('GET', $url, [
                'allow_redirects' => false,
                'http_errors' => false,
                'cookies' => false,
                'proxy' => '',
                'connect_timeout' => min(5, $timeout),
                'timeout' => $timeout,
                'on_headers' => static function (ResponseInterface $received) use (&$response): void {
                    $response = $received;
                },
                'sink' => $sink,
                'headers' => [
                    'User-Agent' => HttpTransport::USER_AGENT,
                    'Accept' => 'text/html,application/xhtml+xml,*/*;q=0.5',
                ],
                'curl' => [CURLOPT_RESOLVE => ["{$bareHost}:{$port}:{$pinned}"]],
            ]);
        } catch (\Throwable $e) {
            if (!$limited || !$response || !$e instanceof RequestException) {
                return HttpResponse::failed($url, $e->getMessage());
            }
        }

        return new HttpResponse($url, $response->getStatusCode(), array_change_key_case($response->getHeaders()), $body);
    }

    /** @return list<string> */
    private static function lookUp(string $host): array
    {
        $ips = @gethostbynamel($host) ?: [];
        $records = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($records as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = (string)$record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }

    private function client(): Client
    {
        return $this->client ??= new Client(['handler' => HandlerStack::create(new CurlHandler())]);
    }
}
