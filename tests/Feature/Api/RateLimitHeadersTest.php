<?php

test('rate limit headers are present on api responses', function (): void {
    [, , $token] = issuedKey('read');

    $this->withToken($token)->getJson('/api/v1/posts')
        ->assertOk()
        ->assertHeader('X-RateLimit-Limit', '60')
        ->assertHeader('X-RateLimit-Remaining');
});
