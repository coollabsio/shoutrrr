<?php

declare(strict_types=1);

use App\Support\DnsResolver;
use Illuminate\Support\Facades\Date;

/**
 * A resolver whose A and AAAA answers come from arrays, counting the lookups it makes.
 *
 * @param  list<string>  $ipv4
 * @param  list<string>  $ipv6
 */
function scriptedDnsResolver(array $ipv4, array $ipv6): DnsResolver
{
    return new class($ipv4, $ipv6) extends DnsResolver
    {
        public int $queries = 0;

        /**
         * @param  list<string>  $v4
         * @param  list<string>  $v6
         */
        public function __construct(private array $v4, private array $v6) {}

        /** @param list<string> $v4 */
        public function answer(array $v4): void
        {
            $this->v4 = $v4;
        }

        protected function ipv4(string $host): array
        {
            $this->queries++;

            return $this->v4;
        }

        protected function ipv6(string $host): array
        {
            return $this->v6;
        }
    };
}

beforeEach(fn () => DnsResolver::forget());
afterEach(fn () => DnsResolver::forget());

test('ipv4 answers come before ipv6 answers, without duplicates', function (): void {
    expect(scriptedDnsResolver(['1.2.3.4', '1.2.3.4', '1.2.3.5'], ['2606:4700::1111'])->lookup('cdn.example.com'))
        ->toBe(['1.2.3.4', '1.2.3.5', '2606:4700::1111']);
});

test('an answer is reused for thirty seconds, then looked up again', function (): void {
    $resolver = scriptedDnsResolver(['1.2.3.4'], []);

    $resolver->lookup('cdn.example.com');
    $resolver->answer(['5.6.7.8']);
    Date::setTestNow(now()->addSeconds(29));
    expect($resolver->lookup('cdn.example.com'))->toBe(['1.2.3.4']);

    Date::setTestNow(now()->addSeconds(2));
    expect($resolver->lookup('cdn.example.com'))->toBe(['5.6.7.8'])
        ->and($resolver->queries)->toBe(2);
});

test('a host that does not resolve is not remembered', function (): void {
    $resolver = scriptedDnsResolver([], []);

    expect($resolver->lookup('nowhere.example'))->toBe([]);
    $resolver->answer(['1.2.3.4']);
    expect($resolver->lookup('nowhere.example'))->toBe(['1.2.3.4']);
});

test('expired answers are dropped when a new one is remembered', function (): void {
    $resolver = scriptedDnsResolver(['1.2.3.4'], []);

    $resolver->lookup('one.example.com');
    $resolver->lookup('two.example.com');
    Date::setTestNow(now()->addSeconds(31));
    $resolver->lookup('three.example.com');

    expect(DnsResolver::rememberedCount())->toBe(1);
});

test('the memo holds at most MAX_REMEMBERED answers, dropping the oldest first', function (): void {
    $resolver = scriptedDnsResolver(['1.2.3.4'], []);

    for ($i = 0; $i <= DnsResolver::MAX_REMEMBERED; $i++) {
        $resolver->lookup("host{$i}.example.com");
    }

    expect(DnsResolver::rememberedCount())->toBe(DnsResolver::MAX_REMEMBERED);

    $queries = $resolver->queries;
    $resolver->lookup('host'.DnsResolver::MAX_REMEMBERED.'.example.com');
    $resolver->lookup('host0.example.com');

    expect($resolver->queries)->toBe($queries + 1);
});
