<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use WeakMap;

/**
 * Some of the app's own URLs carry a secret in their path: a password-reset
 * link, a workspace invitation, a share link. Which ones is read from the route
 * definitions, by the name of their parameters, so a new route with a
 * `{token}` is covered without touching this class.
 */
final class SecretRoutePaths
{
    /** Route parameters whose value is a secret. */
    public const array SECRET_PARAMETERS = ['token'];

    /** What a path segment may not contain, inside a URL or a longer text. */
    private const string SEGMENT = '[^/?#\s"\'<>]+';

    /**
     * Built once per router and rebuilt when its routes change: an event raised
     * before the routes are registered (a fault while booting) must not leave the
     * list empty for the life of the process.
     *
     * @var WeakMap<Router, array{routes: int, patterns: list<string>}>|null
     */
    private static ?WeakMap $patterns = null;

    /**
     * Replace the secret segments of every path of such a route in a text (a URL,
     * a header, a transaction name) with `[Filtered]`.
     */
    public static function redact(string $text): string
    {
        foreach (self::patterns() as $pattern) {
            if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
                continue;
            }

            // From the end, so each replacement leaves the offsets before it valid.
            foreach (array_reverse($matches) as $match) {
                for ($group = count($match) - 1; $group > 0; $group--) {
                    [$segment, $offset] = $match[$group];
                    $text = substr_replace($text, SecretRedactor::FILTERED, $offset, strlen($segment));
                }
            }
        }

        return $text;
    }

    /**
     * One pattern per route with a secret parameter, capturing each secret segment.
     *
     * @return list<string>
     */
    private static function patterns(): array
    {
        if (! app()->bound('router')) {
            return [];
        }

        $router = app('router');
        $routes = $router->getRoutes()->getRoutes();
        self::$patterns ??= new WeakMap;

        if (($cached = self::$patterns[$router] ?? null) !== null && $cached['routes'] === count($routes)) {
            return $cached['patterns'];
        }

        $patterns = array_values(array_filter(array_map(self::pattern(...), $routes)));
        self::$patterns[$router] = ['routes' => count($routes), 'patterns' => $patterns];

        return $patterns;
    }

    private static function pattern(Route $route): ?string
    {
        $isSecret = false;
        $segments = [];

        foreach (explode('/', trim($route->uri(), '/')) as $segment) {
            if (preg_match('/^\{(\w+)\??}$/', $segment, $parameter) === 1) {
                $secret = in_array($parameter[1], self::SECRET_PARAMETERS, true);
                $isSecret = $isSecret || $secret;
                $segments[] = $secret ? '('.self::SEGMENT.')' : self::SEGMENT;
            } else {
                $segments[] = preg_quote($segment, '~');
            }
        }

        return $isSecret ? '~(?<=/)'.implode('/', $segments).'(?=[/?#\s"\'<>]|$)~' : null;
    }
}
