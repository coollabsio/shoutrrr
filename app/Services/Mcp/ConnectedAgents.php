<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\McpGrantWorkspace;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * An MCP connection is one mcp_grant_workspaces row. It is active while its
 * access token, or a refresh token linked to it, can still be used.
 */
class ConnectedAgents
{
    /**
     * @return list<array{id: string, agent_name: string, user: array{id: string, name: string, email: string}, access: string, connected_at: string, last_used_at: ?string}>
     */
    public static function list(string $workspaceId, User $viewer, bool $canManage): array
    {
        $grants = McpGrantWorkspace::query()
            ->where('workspace_id', $workspaceId)
            ->when(! $canManage, fn (Builder $query) => $query->where('user_id', $viewer->id))
            ->tap(fn (Builder $query) => self::scopeActive($query))
            ->with('user:id,name,email')
            ->orderByRaw('last_used_at is null')
            ->orderByDesc('last_used_at')
            ->orderByDesc('created_at')
            ->get();

        $clientNames = DB::table('oauth_clients')
            ->whereIn('id', $grants->pluck('client_id')->unique()->all())
            ->pluck('name', 'id');

        $agents = [];

        foreach ($grants as $grant) {
            $agents[] = [
                'id' => $grant->id,
                'agent_name' => (string) ($clientNames[$grant->client_id] ?? 'Unknown agent'),
                'user' => [
                    'id' => (string) $grant->user_id,
                    'name' => (string) $grant->user?->name,
                    'email' => (string) $grant->user?->email,
                ],
                'access' => $grant->access->value,
                'connected_at' => $grant->created_at->toIso8601String(),
                'last_used_at' => $grant->last_used_at?->toIso8601String(),
            ];
        }

        return $agents;
    }

    public static function isActive(McpGrantWorkspace $grant): bool
    {
        return McpGrantWorkspace::query()
            ->whereKey($grant->getKey())
            ->tap(fn (Builder $query) => self::scopeActive($query))
            ->exists();
    }

    public static function revoke(McpGrantWorkspace $grant): void
    {
        DB::transaction(function () use ($grant): void {
            if ($grant->access_token_id !== null) {
                DB::table('oauth_access_tokens')
                    ->where('id', $grant->access_token_id)
                    ->update(['revoked' => true]);

                DB::table('oauth_refresh_tokens')
                    ->where('access_token_id', $grant->access_token_id)
                    ->update(['revoked' => true]);
            }

            $grant->delete();
        });
    }

    /**
     * @param  Builder<McpGrantWorkspace>  $query
     */
    private static function scopeActive(Builder $query): void
    {
        $query->whereNotNull('access_token_id')
            ->where(function (Builder $query): void {
                $query->whereExists(fn ($sub) => $sub->select(DB::raw(1))
                    ->from('oauth_access_tokens')
                    ->whereColumn('oauth_access_tokens.id', 'mcp_grant_workspaces.access_token_id')
                    ->where('oauth_access_tokens.revoked', false)
                    ->where(fn ($q) => $q->whereNull('oauth_access_tokens.expires_at')
                        ->orWhere('oauth_access_tokens.expires_at', '>', now())))
                    ->orWhereExists(fn ($sub) => $sub->select(DB::raw(1))
                        ->from('oauth_refresh_tokens')
                        ->whereColumn('oauth_refresh_tokens.access_token_id', 'mcp_grant_workspaces.access_token_id')
                        ->where('oauth_refresh_tokens.revoked', false)
                        ->where(fn ($q) => $q->whereNull('oauth_refresh_tokens.expires_at')
                            ->orWhere('oauth_refresh_tokens.expires_at', '>', now())));
            });
    }
}
