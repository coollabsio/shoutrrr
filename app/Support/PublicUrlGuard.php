<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Decides whether the host of a user-supplied URL is safe to call: not a
 * local-only name, and (unless private networks are explicitly allowed) every
 * address it resolves to is publicly routable. It is the one place that reads
 * and normalises the host of such a URL, and builds the request options that
 * keep the connection on the address it checked.
 */
class PublicUrlGuard
{
    public function __construct(private readonly DnsResolver $dns) {}

    /**
     * Check the URL's host and return the HTTP client options that keep the
     * request on the checked address: the connection is pinned to it (no DNS
     * rebinding between check and connect), redirects are not followed, no
     * environment proxy is used (a proxy would resolve the host itself), and no
     * compressed body is requested or unpacked (a small one can expand without
     * limit, past any size cap counted on the wire).
     *
     * @return array{allow_redirects: false, proxy: '', decode_content: false, curl: array<int, list<string>>}
     *
     * @throws RefusedHostException|UnresolvableHostException
     */
    public function requestOptions(string $url, bool $allowPrivate = false): array
    {
        $host = $this->normalise((string) parse_url($url, PHP_URL_HOST));

        return [
            'allow_redirects' => false,
            'proxy' => '',
            'decode_content' => false,
            'curl' => $this->pinnedResolution($host, $url, $this->addresses($host, $allowPrivate)),
        ];
    }

    /**
     * Resolve the host and return its addresses, refusing it when it is a
     * local-only name (unless $allowPrivate), does not resolve, or (unless
     * $allowPrivate) resolves to any non-public address. Hosts curl would rewrite
     * before connecting (Unicode, percent-encoded) are always refused, because the
     * address pin must name exactly the host curl connects to.
     *
     * @return non-empty-list<string>
     *
     * @throws RefusedHostException|UnresolvableHostException
     */
    public function addresses(string $host, bool $allowPrivate = false): array
    {
        $host = $this->normalise($host);

        if ($host === '' || str_ends_with($host, '.')) {
            throw new RefusedHostException('That host is not allowed.');
        }

        if (! $allowPrivate && ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal'))) {
            throw new RefusedHostException('That host is not allowed.');
        }

        $isIpLiteral = filter_var($host, FILTER_VALIDATE_IP) !== false;

        if (! $isIpLiteral && preg_match('/^[a-z0-9_]([a-z0-9._-]*[a-z0-9_])?$/D', $host) !== 1) {
            throw new RefusedHostException('That host is not allowed.');
        }

        $ips = $isIpLiteral ? [$host] : $this->dns->lookup($host);

        if ($ips === []) {
            throw new UnresolvableHostException('That host could not be resolved.');
        }

        if (! $allowPrivate) {
            foreach ($ips as $ip) {
                if (! $this->isPublic($ip)) {
                    throw new RefusedHostException('That host resolves to a private or reserved address.');
                }
            }
        }

        return $ips;
    }

    public function isPublic(string $ip): bool
    {
        // NAT64 (64:ff9b::/96, RFC 6052): a DNS64 resolver on an IPv6-only server
        // answers with the IPv4 address embedded in the last 32 bits, and the NAT64
        // gateway connects to that IPv4 address, so it is as public as it is.
        $packed = @inet_pton($ip);
        if (is_string($packed) && strlen($packed) === 16 && str_starts_with($packed, "\x00\x64\xff\x9b".str_repeat("\x00", 8))) {
            return $this->isPublic((string) inet_ntop(substr($packed, 12)));
        }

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

    private function normalise(string $host): string
    {
        return strtolower(trim($host, '[]'));
    }

    /**
     * The curl option that pins the connection to every checked address, IPv4
     * first, so curl can fall back to the next one when an address does not
     * answer. An IP literal needs no pin: nothing is resolved at connect time.
     *
     * @param  non-empty-list<string>  $ips
     * @return array<int, list<string>>
     */
    private function pinnedResolution(string $host, string $url, array $ips): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [];
        }

        $port = parse_url($url, PHP_URL_PORT) ?: (strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https' ? 443 : 80);

        // CURLOPT_RESOLVE entries are HOST:PORT:ADDRESS[,ADDRESS]. An IPv6 address
        // must be bracketed here or the entry is unparseable and curl silently falls
        // back to its own DNS resolution, voiding the rebinding protection.
        $isIpv6 = static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        $ipv4 = array_filter($ips, static fn (string $ip): bool => ! $isIpv6($ip));
        $ipv6 = array_map(static fn (string $ip): string => "[{$ip}]", array_filter($ips, $isIpv6));

        return [CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $host, $port, implode(',', [...$ipv4, ...$ipv6]))]];
    }
}
