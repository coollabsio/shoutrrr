<?php

test('openapi spec is publicly reachable without a bearer token', function (): void {
    $response = $this->getJson('/api/v1/openapi.json');

    $response->assertOk();

    $spec = $response->json();

    expect($spec)->toBeArray();
    expect($spec['openapi'])->toBeString()->toStartWith('3.');
});

test('openapi spec documents the real api/v1 paths', function (): void {
    $paths = $this->getJson('/api/v1/openapi.json')->json('paths');

    expect($paths)->toBeArray()->not->toBeEmpty();

    $keys = array_keys($paths);

    expect(collect($keys)->contains(fn (string $path): bool => str_contains($path, 'posts')))->toBeTrue();
    expect(collect($keys)->contains(
        fn (string $path): bool => str_contains($path, 'connected-accounts') || str_contains($path, 'account-sets')
    ))->toBeTrue();
});

test('openapi spec declares a bearer security scheme', function (): void {
    $schemes = $this->getJson('/api/v1/openapi.json')->json('components.securitySchemes');

    expect($schemes)->toBeArray()->not->toBeEmpty();

    $hasBearerScheme = collect($schemes)->contains(
        fn (array $scheme): bool => ($scheme['type'] ?? null) === 'http' && ($scheme['scheme'] ?? null) === 'bearer'
    );

    expect($hasBearerScheme)->toBeTrue();
});

test('openapi spec documents the video upload endpoints', function (): void {
    $paths = $this->getJson('/api/v1/openapi.json')->json('paths');

    expect($paths)->toHaveKeys(['/media/video/upload-url', '/media/video']);
});

test('openapi spec documents the readiness check endpoint', function (): void {
    $paths = $this->getJson('/api/v1/openapi.json')->json('paths');

    expect($paths)->toHaveKey('/posts/{id}/check');
});

test('openapi spec explains publish refusals and idempotency', function (): void {
    $spec = json_encode($this->getJson('/api/v1/openapi.json')->json(), JSON_THROW_ON_ERROR);

    expect($spec)->toContain('402')
        ->toContain('Idempotency-Key')
        ->toContain('X-RateLimit-Remaining');
});

test('openapi spec offers the Idempotency-Key header on writes only', function (): void {
    $paths = $this->getJson('/api/v1/openapi.json')->json('paths');
    $headerNames = fn (array $operation): array => collect($operation['parameters'] ?? [])
        ->where('in', 'header')->pluck('name')->all();

    expect($headerNames($paths['/posts']['post']))->toContain('Idempotency-Key')
        ->and($headerNames($paths['/posts/{id}/publish']['post']))->toContain('Idempotency-Key')
        ->and($headerNames($paths['/posts']['get']))->not->toContain('Idempotency-Key');
});
