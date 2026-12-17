<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Date;

/**
 * Looks up the addresses a hostname resolves to. Kept as its own class (and not
 * final) so tests can replace the answer without touching real DNS.
 *
 * An answer is remembered in this process for TTL_SECONDS, so a burst of
 * requests to one host (a thread of posts, a poll cycle) does not repeat the
 * lookup. Every caller pins its connection to the addresses it was given, so a
 * remembered answer cannot be swapped between check and connect.
 */
class DnsResolver
{
    private const int TTL_SECONDS = 30;

    /**
     * The most answers remembered at once; the oldest is dropped first.
     */
    public const int MAX_REMEMBERED = 256;

    /** @var array<string, array{expires: int, ips: list<string>}> */
    private static array $remembered = [];

    /**
     * Forget every remembered answer.
     */
    public static function forget(): void
    {
        self::$remembered = [];
    }

    /**
     * How many answers are remembered right now.
     */
    public static function rememberedCount(): int
    {
        return count(self::$remembered);
    }

    /**
     * A and AAAA records for the host, as plain address strings, IPv4 first.
     *
     * @return list<string>
     */
    public function lookup(string $host): array
    {
        $now = Date::now()->getTimestamp();
        $remembered = self::$remembered[$host] ?? null;

        if ($remembered !== null && $remembered['expires'] > $now) {
            return $remembered['ips'];
        }

        $ips = array_values(array_unique([...$this->ipv4($host), ...$this->ipv6($host)]));

        if ($ips !== []) {
            $this->remember($host, $ips, $now);
        }

        return $ips;
    }

    /**
     * Store an answer after dropping expired ones, and the oldest ones while
     * the memo is full, so a long-running worker's memo stays bounded.
     *
     * @param  list<string>  $ips
     */
    private function remember(string $host, array $ips, int $now): void
    {
        unset(self::$remembered[$host]);

        self::$remembered = array_filter(self::$remembered, static fn (array $answer): bool => $answer['expires'] > $now);

        while (count(self::$remembered) >= self::MAX_REMEMBERED) {
            unset(self::$remembered[array_key_first(self::$remembered)]);
        }

        self::$remembered[$host] = ['expires' => $now + self::TTL_SECONDS, 'ips' => $ips];
    }

    /**
     * @return list<string>
     */
    protected function ipv4(string $host): array
    {
        return gethostbynamel($host) ?: [];
    }

    /**
     * @return list<string>
     */
    protected function ipv6(string $host): array
    {
        $records = @dns_get_record($host, DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(static fn (array $record): ?string => $record['ipv6'] ?? null, $records)));
    }
}
