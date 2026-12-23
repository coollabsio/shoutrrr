<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\Workspace;

const SERVER_CARD_PATHS = ['/mcp/server-card', '/.well-known/mcp/server-card.json'];

test('the card has the required fields and a valid name', function (): void {
    $card = $this->getJson('/mcp/server-card')->assertOk()->json();

    expect($card['$schema'])->toBe('https://static.modelcontextprotocol.io/schemas/v1/server-card.schema.json')
        ->and($card['name'])->toMatch('/^[a-zA-Z0-9.-]+\/[a-zA-Z0-9._-]+$/')
        ->and($card['name'])->toBe('com.shoutrrr/shoutrrr')
        ->and($card['version'])->not->toBeEmpty()
        ->and(mb_strlen($card['description']))->toBeLessThanOrEqual(100)
        ->and($card['remotes'][0]['type'])->toBe('streamable-http')
        ->and($card['remotes'][0]['url'])->toBe(url('/mcp'))
        ->and($card['remotes'][0]['supportedProtocolVersions'])->toBeArray()->not->toBeEmpty()
        ->and($card['icons'][0])->toBe(['src' => asset('favicon.svg'), 'mimeType' => 'image/svg+xml'])
        ->and($card)->not->toHaveKey('tools');
});

test('an untagged build with an empty APP_VERSION serves the dev version', function (?string $version): void {
    config(['app.version' => $version]);

    expect($this->getJson('/mcp/server-card')->assertOk()->json('version'))->toBe('0.0.0-dev');
})->with([
    'empty' => [''],
    'unset' => [null],
]);

test('the card is served at both paths with the right content type and CORS', function (string $path): void {
    $response = $this->get($path)->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('application/mcp-server-card+json');
    $response->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertHeader('Access-Control-Allow-Methods', 'GET')
        ->assertHeader('Access-Control-Allow-Headers', 'Content-Type, If-None-Match')
        ->assertHeader('Access-Control-Expose-Headers', 'ETag');
    expect($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=3600');
    expect($response->headers->get('ETag'))->toMatch('/^"[a-f0-9]{40}"$/');
})->with(SERVER_CARD_PATHS);

test('the catalog points at the card', function (): void {
    $response = $this->get('/.well-known/ai-catalog.json')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('application/ai-catalog+json');
    $response->assertHeader('Access-Control-Allow-Origin', '*');

    expect(json_decode((string) $response->getContent(), true))->toBe([
        'specVersion' => '1.0',
        'entries' => [[
            'identifier' => 'urn:air:'.request()->getHost().':mcp:shoutrrr',
            'type' => 'application/mcp-server-card+json',
            'url' => url('/mcp/server-card'),
        ]],
    ]);
});

test('a matching If-None-Match returns 304 with an empty body', function (string $path): void {
    $etag = $this->get($path)->headers->get('ETag');

    $response = $this->get($path, ['If-None-Match' => $etag])->assertStatus(304);

    expect((string) $response->getContent())->toBe('');
    $response->assertHeader('Access-Control-Allow-Origin', '*');
    expect($response->headers->get('ETag'))->toBe($etag);
})->with([...SERVER_CARD_PATHS, '/.well-known/ai-catalog.json']);

test('the card contains no user or workspace data', function (): void {
    $user = User::factory()->create(['email' => 'private-person@example.test']);
    $workspace = Workspace::factory()->create(['name' => 'Secret Workspace Name']);

    $body = (string) $this->actingAs($user)->get('/mcp/server-card')->assertOk()->getContent();

    expect($body)->not->toContain('private-person@example.test')
        ->and($body)->not->toContain('Secret Workspace Name');
});

test('the GET /mcp landing page still works', function (): void {
    $this->get('/mcp', ['Accept' => 'text/html'])
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('mcp/landing'));
});

test('weak, listed and wildcard If-None-Match values return 304 and a mismatch returns 200', function (string $path): void {
    $etag = $this->get($path)->headers->get('ETag');

    foreach (['W/'.$etag, '"other", '.$etag, '*'] as $header) {
        $this->get($path, ['If-None-Match' => $header])->assertStatus(304)
            ->assertHeader('Access-Control-Allow-Origin', '*');
    }

    $this->get($path, ['If-None-Match' => '"other"'])->assertOk();
})->with([...SERVER_CARD_PATHS, '/.well-known/ai-catalog.json']);
