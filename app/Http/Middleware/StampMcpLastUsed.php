<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\McpGrantWorkspace;
use Closure;
use Illuminate\Http\Request;
use Laravel\Passport\AccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records when an MCP connection was last used, at most once a minute per
 * connection so a busy agent does not write on every call.
 */
class StampMcpLastUsed
{
    public function handle(Request $request, Closure $next): Response
    {
        $accessToken = $request->user()?->currentAccessToken();
        $tokenId = $accessToken instanceof AccessToken ? $accessToken->oauth_access_token_id : null;

        if (is_string($tokenId)) {
            McpGrantWorkspace::query()
                ->where('access_token_id', $tokenId)
                ->where(fn ($query) => $query
                    ->whereNull('last_used_at')
                    ->orWhere('last_used_at', '<', now()->subSeconds(60)))
                ->update(['last_used_at' => now()]);
        }

        return $next($request);
    }
}
