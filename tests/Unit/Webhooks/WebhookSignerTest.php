<?php

declare(strict_types=1);

use App\Models\Webhook;
use App\Services\Webhooks\WebhookSigner;
use Illuminate\Support\Facades\DB;

test('signs the published Standard Webhooks example', function (): void {
    $signature = app(WebhookSigner::class)->sign(
        ['whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw'], 'msg_p5jXN8AQM9LWM0D4loKWxJek', 1614265330, '{"test": 2432232314}',
    );

    expect($signature)->toBe('v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=');
});

test('a new secret is whsec_ plus 32 random bytes', function (): void {
    $secret = WebhookSigner::newSecret();

    expect($secret)->toStartWith('whsec_')
        ->and(strlen((string) base64_decode(substr($secret, 6), true)))->toBe(32)
        ->and(WebhookSigner::newSecret())->not->toBe($secret);
});

test('two secrets give two space-separated signatures', function (): void {
    $first = WebhookSigner::newSecret();
    $second = WebhookSigner::newSecret();
    $signer = app(WebhookSigner::class);

    $both = $signer->sign([$first, $second], 'id', 1, 'body');

    expect($both)->toBe($signer->sign([$first], 'id', 1, 'body').' '.$signer->sign([$second], 'id', 1, 'body'))
        ->and(explode(' ', $both))->toHaveCount(2);
});

test('the previous secret signs until it expires', function (): void {
    $webhook = Webhook::factory()->create([
        'previous_secret' => WebhookSigner::newSecret(),
        'previous_secret_expires_at' => now()->addDay(),
    ]);

    $this->travel(23)->hours();
    expect($webhook->signingSecrets())->toHaveCount(2)
        ->and($webhook->signingSecrets()[0])->toBe($webhook->secret)
        ->and($webhook->signingSecrets()[1])->toBe($webhook->previous_secret);

    $this->travel(2)->hours();
    expect($webhook->signingSecrets())->toBe([$webhook->secret]);
});

test('secrets are encrypted at rest and hidden', function (): void {
    $webhook = Webhook::factory()->create(['previous_secret' => WebhookSigner::newSecret()]);

    $raw = DB::table('webhooks')->where('id', $webhook->id)->first();

    expect($raw->secret)->not->toContain('whsec_')
        ->and($raw->previous_secret)->not->toContain('whsec_')
        ->and($webhook->fresh()->secret)->toStartWith('whsec_')
        ->and($webhook->toArray())->not->toHaveKeys(['secret', 'previous_secret']);
});

test('a secret that is not valid base64 is refused', function (string $secret): void {
    expect(fn () => app(WebhookSigner::class)->sign([$secret], 'id', 1, 'body'))
        ->toThrow(InvalidArgumentException::class);
})->with(['whsec_!!!not base64!!!', 'whsec_', 'nonsense']);

test('the private networks setting reads off and no as false', function (string $value, bool $expected): void {
    $_ENV['WEBHOOKS_ALLOW_PRIVATE_NETWORKS'] = $_SERVER['WEBHOOKS_ALLOW_PRIVATE_NETWORKS'] = $value;

    try {
        expect((require base_path('config/webhooks.php'))['allow_private_networks'])->toBe($expected);
    } finally {
        unset($_ENV['WEBHOOKS_ALLOW_PRIVATE_NETWORKS'], $_SERVER['WEBHOOKS_ALLOW_PRIVATE_NETWORKS']);
    }
})->with([['off', false], ['no', false], ['0', false], ['false', false], ['on', true], ['yes', true], ['1', true], ['true', true]]);
