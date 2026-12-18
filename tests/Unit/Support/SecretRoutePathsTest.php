<?php

declare(strict_types=1);

use App\Support\SecretRoutePaths;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router;

test('a reset link is filtered once its route is registered, even if an event came before any route', function () {
    $router = new Router(new Dispatcher, app());
    app()->instance('router', $router);

    expect(SecretRoutePaths::redact('https://example.test/reset-password/abc123'))->toBe('https://example.test/reset-password/abc123');

    $router->get('reset-password/{token}', fn () => '');
    $router->getRoutes()->refreshNameLookups();

    expect(SecretRoutePaths::redact('https://example.test/reset-password/abc123'))->toBe('https://example.test/reset-password/[Filtered]');
});
