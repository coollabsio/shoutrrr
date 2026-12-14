<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\McpGrantWorkspace;
use App\Models\User;
use App\Services\Mcp\ConnectedAgents;
use App\Support\UuidKey;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ConnectedAgentsController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $workspaceId = $user->current_workspace_id;
        abort_if($workspaceId === null, 404);

        $canManage = $this->canManage($user, $workspaceId);

        return Inertia::render('settings/workspace/agents', [
            'agents' => ConnectedAgents::list($workspaceId, $user, $canManage),
            'canManage' => $canManage,
            'mcpUrl' => url('/mcp'),
        ]);
    }

    public function destroy(Request $request, string $grant): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $workspaceId = $user->current_workspace_id;
        abort_if($workspaceId === null, 404);

        $connection = UuidKey::find(McpGrantWorkspace::query()->where('workspace_id', $workspaceId), $grant);
        abort_if($connection === null, 404);

        abort_unless(
            (string) $connection->user_id === (string) $user->id || $this->canManage($user, $workspaceId),
            403,
        );

        ConnectedAgents::revoke($connection);

        return back()->with('success', 'Agent disconnected.');
    }

    private function canManage(User $user, string $workspaceId): bool
    {
        return $user->hasAllPermissions(['workspace.settings.manage'], $workspaceId);
    }
}
