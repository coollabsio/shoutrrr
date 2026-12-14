<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Looks up the addresses a hostname resolves to. Kept as its own class (and not
 * final) so tests can replace the answer without touching real DNS.
 */
class DnsResolver
{
    /**
     * A and AAAA records for the host, as plain address strings.
     *
     * @return list<string>
     */
    public function lookup(string $host): array
    {
        $records = @dns_get_record($host, DNS_AAAA) ?: [];

        $ipv6 = array_map(static fn (array $record): ?string => $record['ipv6'] ?? null, $records);

        return array_values(array_unique(array_filter([
            ...(gethostbynamel($host) ?: []),
            ...$ipv6,
        ])));
    }
}
