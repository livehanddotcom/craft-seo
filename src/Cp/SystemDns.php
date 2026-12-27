<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Engine\Crawl\DnsResolver;

/**
 * DNS lookups through the server's own resolver (PHP's dns_get_record),
 * for checking crawlers (engine BotVerifier). Only ever called from a
 * queue job: a slow resolver must never hold up a page.
 *
 * dns_get_record() returns [] when a name has no such record and false when
 * the lookup itself failed, which keeps "no PTR record" (the address isn't
 * the crawler's) apart from "couldn't ask" (ask again later).
 */
final class SystemDns implements DnsResolver
{
    public function reverse(string $ip): ?string
    {
        $name = self::arpaName($ip);
        if ($name === null) {
            return '';
        }
        $records = @dns_get_record($name, DNS_PTR);
        if ($records === false) {
            return null;
        }
        foreach ($records as $record) {
            if (is_string($record['target'] ?? null) && $record['target'] !== '') {
                return $record['target'];
            }
        }

        return '';
    }

    public function forward(string $host): ?array
    {
        $a = @dns_get_record($host, DNS_A);
        $aaaa = @dns_get_record($host, DNS_AAAA);
        if ($a === false && $aaaa === false) {
            return null;
        }
        $addresses = [];
        foreach ([...($a ?: []), ...($aaaa ?: [])] as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($address)) {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }

    /** The in-addr.arpa or ip6.arpa name for an address's PTR record. */
    public static function arpaName(string $ip): ?string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return null;
        }
        if (strlen($packed) === 4) {
            return implode('.', array_reverse(explode('.', (string)inet_ntop($packed)))) . '.in-addr.arpa';
        }

        return implode('.', array_reverse(str_split(bin2hex($packed)))) . '.ip6.arpa';
    }
}
