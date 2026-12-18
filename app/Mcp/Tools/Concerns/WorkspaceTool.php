<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Enums\IdempotencyAttemptKind;
use App\Enums\McpAccess;
use App\Enums\PostStatus;
use App\Mcp\Support\StoredToolError;
use App\Models\IdempotencyKey;
use App\Models\McpGrantWorkspace;
use App\Models\Post;
use App\Models\User;
use App\Services\Api\IdempotencyStore;
use App\Services\Billing\WorkspaceSubscriptionGate;
use App\Services\Posts\PostNotPublishableException;
use App\Services\Posts\PostReadiness;
use App\Support\PostView;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Passport\AccessToken;
use Throwable;

/**
 * Base for all workspace-scoped MCP tools. Resolves the workspace bound to the
 * caller's OAuth access token and installs the same `workspace_id` Context that
 * WorkspaceMiddleware sets for web requests, so model global-scopes and policies
 * behave identically. Also overrides the in-memory current_workspace_id so service
 * code that reads it operates on the bound workspace, not the user's last web choice.
 */
abstract class WorkspaceTool extends Tool
{
    /**
     * The class name without "Tool", in snake_case (CreatePostTool is create_post),
     * which is how the server instructions and tool descriptions name each tool.
     */
    public function name(): string
    {
        return Str::snake(Str::beforeLast(class_basename($this), 'Tool'));
    }

    /**
     * The workspace binding for the current access token, or null.
     */
    protected function grant(Request $request): ?McpGrantWorkspace
    {
        $accessToken = $request->user()?->currentAccessToken();

        if (! $accessToken instanceof AccessToken) {
            return null;
        }

        return McpGrantWorkspace::query()->where('access_token_id', $accessToken->oauth_access_token_id)->first();
    }

    /**
     * Resolve the workspace id bound to the current access token, or null.
     */
    protected function workspaceId(Request $request): ?string
    {
        return $this->grant($request)?->workspace_id;
    }

    /**
     * What this connection may do, as chosen at consent. A missing binding reads
     * as Full here; bindWorkspace() refuses such calls anyway.
     */
    protected function access(Request $request): McpAccess
    {
        return $this->grant($request)->access ?? McpAccess::Full;
    }

    /**
     * Refuse a write on a read-only connection. Returns an error Response to
     * return immediately, or null to proceed.
     */
    protected function requireWriteAccess(Request $request): ?Response
    {
        if ($this->access($request) === McpAccess::ReadOnly) {
            return Response::error('This connection is read-only. Reconnect with full access to make changes.');
        }

        return null;
    }

    /**
     * Install workspace scope for this tool call. Returns the workspace id, or null
     * if no binding exists (the tool should error).
     */
    protected function bindWorkspace(Request $request): ?string
    {
        $workspaceId = $this->workspaceId($request);

        if ($workspaceId === null) {
            return null;
        }

        /** @var User|null $user */
        $user = $request->user();

        // A token's grant must not outlive the user's membership: if the user has
        // been removed from (or left) the bound workspace, deny even though a stale
        // grant row still exists. The web path re-checks membership on every policy
        // call; this gives MCP the same guarantee.
        if ($user === null || ! $user->isMemberOfWorkspace($workspaceId)) {
            return null;
        }

        Context::add('workspace_id', $workspaceId);
        $user->current_workspace_id = $workspaceId; // in-memory only, not saved

        return $workspaceId;
    }

    /**
     * Authorize an ability against the bound user/workspace using the same policies
     * the web controllers use, so MCP write tools never grant more than the web UI.
     * Call after bindWorkspace(). Returns an error Response to return immediately on
     * denial, or null to proceed.
     */
    protected function authorize(Request $request, string $ability, Model|string $arguments): ?Response
    {
        $user = $request->user();

        if ($user === null || Gate::forUser($user)->denies($ability, $arguments)) {
            return Response::error('You do not have permission to perform this action in this workspace.');
        }

        return null;
    }

    /**
     * Guard an outward-facing or irreversible action behind an explicit confirm flag.
     * Returns an error Response to return immediately when unconfirmed, or null to
     * proceed. Pass `$reversible` for an action that can be undone, which leaves out
     * the warning that it can't.
     */
    protected function requireConfirmation(Request $request, string $consequence, bool $reversible = false): ?Response
    {
        if ($request->get('confirm') === true) {
            return null;
        }

        return Response::error(
            $consequence.($reversible ? ' ' : ' This action cannot be undone. ').'Confirm with the human, then call again with confirm set to true.'
        );
    }

    /**
     * A single post as structured tool output, with its publish readiness.
     */
    protected function postResponse(Post $post): ResponseFactory
    {
        return Response::structured($this->postPayload($post));
    }

    /**
     * A single post, freshly loaded, with its publish readiness.
     *
     * @return array<string, mixed>
     */
    protected function postPayload(Post $post): array
    {
        return PostView::withReadiness($post->fresh(['targets.account', 'media']) ?? $post);
    }

    /**
     * Run a write once per `idempotency_key`. Without a key the closure simply
     * runs. With one, the first call runs and its result is stored for 24 hours,
     * scoped to this user, OAuth client, and workspace (so a token refresh keeps
     * it); a repeat with the same arguments returns the stored result instead of
     * acting twice. Error Responses are never stored, so a failed call can be
     * retried with the same key; a StoredToolError is stored and replayed as the
     * same error, for sends that may have landed.
     *
     * @param  Closure(): (array<string, mixed>|Response|StoredToolError)  $run
     */
    protected function idempotent(Request $request, Closure $run): Response|ResponseFactory
    {
        $key = $request->get('idempotency_key');

        if ($key === null || $key === '') {
            return $this->toToolResponse($run());
        }

        if (! is_string($key) || preg_match('/^[\x21-\x7E]{1,255}$/', $key) !== 1) {
            return Response::error('idempotency_key must be 1-255 visible ASCII characters.');
        }

        $grant = $this->grant($request);

        if (! $grant instanceof McpGrantWorkspace) {
            return $this->toToolResponse($run());
        }

        $arguments = $request->all();
        unset($arguments['idempotency_key']);

        $store = app(IdempotencyStore::class);
        $attempt = $store->begin(
            "mcp:{$grant->user_id}:{$grant->client_id}:{$grant->workspace_id}",
            $key,
            'TOOL',
            $this->name(),
            IdempotencyStore::hashRequest('TOOL', $this->name(), $arguments),
        );

        if ($attempt->kind === IdempotencyAttemptKind::Mismatch) {
            return Response::error(IdempotencyStore::MISMATCH_MESSAGE);
        }

        if ($attempt->kind === IdempotencyAttemptKind::InFlight || ! $attempt->record instanceof IdempotencyKey) {
            return Response::error(IdempotencyStore::IN_FLIGHT_MESSAGE.' Retry in a moment.');
        }

        if ($attempt->kind === IdempotencyAttemptKind::Replay) {
            /** @var array<string, mixed> $stored */
            $stored = json_decode((string) $attempt->record->response_body, true, flags: JSON_THROW_ON_ERROR);

            if (is_string($stored['__error'] ?? null)) {
                return Response::error($stored['__error']);
            }

            return Response::structured($stored);
        }

        try {
            $result = $run();
        } catch (Throwable $e) {
            $store->release($attempt->record);

            throw $e;
        }

        if ($result instanceof Response) {
            $store->release($attempt->record);

            return $result;
        }

        if ($result instanceof StoredToolError) {
            $store->complete($attempt->record, 200, 'application/json', json_encode(['__error' => $result->message], JSON_THROW_ON_ERROR));

            return Response::error($result->message);
        }

        $store->complete($attempt->record, 200, 'application/json', json_encode($result, JSON_THROW_ON_ERROR));

        return Response::structured($result);
    }

    /**
     * @param  array<string, mixed>|Response|StoredToolError  $result
     */
    private function toToolResponse(array|Response|StoredToolError $result): Response|ResponseFactory
    {
        if ($result instanceof StoredToolError) {
            return Response::error($result->message);
        }

        return $result instanceof Response ? $result : Response::structured($result);
    }

    /**
     * Refuse to send a deleted post, or to turn it back into a draft.
     */
    protected function refuseDeleted(Post $post): ?Response
    {
        return $post->status === PostStatus::Deleted ? Response::error('This post was deleted.') : null;
    }

    /**
     * Refuse scheduling, queueing or unscheduling a post that is publishing or
     * was sent, which must not go back into the pipeline or become a draft.
     */
    protected function refuseUnschedulable(Post $post): ?Response
    {
        return $post->status->canBeScheduled() || $post->status === PostStatus::Deleted
            ? null
            : Response::error(PostStatus::SCHEDULE_REFUSAL);
    }

    /**
     * Refuse scheduling, queueing, or publishing a post the workspace may not
     * publish (subscription) or the platforms would reject (readiness). The
     * readiness body is appended as JSON so an agent sees `issues`/`blocked`.
     */
    protected function refuseUnpublishable(Post $post): ?Response
    {
        if (! app(WorkspaceSubscriptionGate::class)->canPublish($post->workspace()->firstOrFail())) {
            return Response::error('Subscribe to publish this post.');
        }

        try {
            app(PostReadiness::class)->ensurePublishable($post);
        } catch (PostNotPublishableException $e) {
            return Response::error($e->getMessage()."\n".json_encode($e->body(), JSON_THROW_ON_ERROR));
        }

        return null;
    }
}
