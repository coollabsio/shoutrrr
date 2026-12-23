<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Client\Response;

/**
 * Why a token endpoint refused, in the platform's own words. Only its error
 * fields count, never the raw body: a proxy's block page can repeat the request
 * URL, and some platforms take the token in it.
 */
final class TokenEndpointError
{
    /**
     * The error text, or null when the response has none. Platforms send `error`
     * as a code or as an object with a message.
     */
    public static function message(Response $response): ?string
    {
        foreach (['error_description', 'error.message', 'error', 'message'] as $field) {
            $value = $response->json($field);

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
