<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Decides whether the host of a user-supplied URL is safe to call: not a
 * local-only name, and (unless private networks are explicitly allowed) every
 * address it resolves to is publicly routable.
 */
class PublicUrlGuard
{
    /** IPv6 prefixes (hex) that the global-range filter lets through but we refuse. */
    private const array REFUSED_IPV6_PREFIXES = [
        ['ff', 8],           // multicast ff00::/8
        ['0064ff9b', 32],    // NAT64 64:ff9b::/32, includes 64:ff9b::/96 and 64:ff9b:1::/48
        ['2002', 16],        // 6to4 2002::/16, embeds an arbitrary IPv4 address
    ];

    public function __construct(private readonly DnsResolver $dns) {}

    /**
     * Resolve the host and return its addresses, refusing it when it is a
     * local-only name (unless $allowPrivate), does not resolve, or (unless $allowPrivate) resolves to
     * any non-public address.
     *
     * @return non-empty-list<string>
     *
     * @throws RuntimeException
     */
    public function addresses(string $host, bool $allowPrivate = false): array
    {
        $host = strtolower(trim($host, '[]'));

        if ($host === '' || str_ends_with($host, '.')) {
            throw new RuntimeException('That host is not allowed.');
        }

        if (! $allowPrivate && ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal'))) {
            throw new RuntimeException('That host is not allowed.');
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->dns->lookup($host);

        if ($ips === []) {
            throw new RuntimeException('That host could not be resolved.');
        }

        if (! $allowPrivate) {
            foreach ($ips as $ip) {
                if (! $this->isPublic($ip)) {
                    throw new RuntimeException('That host resolves to a private or reserved address.');
                }
            }
        }

        return $ips;
    }

    public function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        $packed = inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 4) {
            return (ord($packed[0]) & 0xF0) !== 0xE0; // 224.0.0.0/4 multicast
        }

        // IPv4-mapped ::ffff:0:0/96 is judged by the IPv4 address it carries.
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return $this->isPublic((string) inet_ntop(substr($packed, 12)));
        }

        $hex = bin2hex($packed);
        foreach (self::REFUSED_IPV6_PREFIXES as [$prefix, $bits]) {
            if (str_starts_with($hex, substr($prefix, 0, intdiv($bits, 4)))) {
                return false;
            }
        }

        return true;
    }
}
