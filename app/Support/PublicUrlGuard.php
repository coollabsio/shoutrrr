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
    public function __construct(private readonly DnsResolver $dns) {}

    /**
     * Resolve the host and return its addresses, refusing it when it is a
     * local-only name (unless $allowPrivate), does not resolve, or (unless
     * $allowPrivate) resolves to any non-public address. Hosts curl would rewrite
     * before connecting (Unicode, percent-encoded) are always refused, because the
     * address pin must name exactly the host curl connects to.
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

        $isIpLiteral = filter_var($host, FILTER_VALIDATE_IP) !== false;

        if (! $isIpLiteral && preg_match('/^[a-z0-9_]([a-z0-9._-]*[a-z0-9_])?$/D', $host) !== 1) {
            throw new RuntimeException('That host is not allowed.');
        }

        $ips = $isIpLiteral ? [$host] : $this->dns->lookup($host);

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

        // IPv6 is public only inside 2000::/3, minus 6to4 (2002::/16, embeds any
        // IPv4 address) and 3fff::/20 (documentation).
        $isGlobalUnicast = (ord($packed[0]) & 0xE0) === 0x20;
        $isSixToFour = $packed[0] === "\x20" && $packed[1] === "\x02";
        $isDocumentation = $packed[0] === "\x3f" && $packed[1] === "\xff" && (ord($packed[2]) & 0xF0) === 0;

        return $isGlobalUnicast && ! $isSixToFour && ! $isDocumentation;
    }
}
