<?php

use App\Mcp\Support\StoredToolError;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\IdempotencyKey;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('idem_disposition_probe')]
#[Description('Test-only probe for idempotent() dispositions.')]
class IdemDispositionProbeTool extends WorkspaceTool
{
    public static int $runs = 0;

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->idempotent($request, function () use ($request): array|Response|StoredToolError {
            self::$runs++;

            return match ($request->get('mode')) {
                'stored' => new StoredToolError('The reply may have been sent. Check the thread first.'),
                'error' => Response::error('plain failure'),
                default => ['ok' => true],
            };
        });
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'mode' => $schema->string(),
            'idempotency_key' => $schema->string(),
        ];
    }
}

class IdemDispositionProbeServer extends Server
{
    protected array $tools = [IdemDispositionProbeTool::class];
}

beforeEach(function (): void {
    IdemDispositionProbeTool::$runs = 0;
});

function idemDispositionActor(): User
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    return $user;
}

test('StoredToolError is replayed as the same error without rerunning', function (): void {
    $user = idemDispositionActor();
    $args = ['mode' => 'stored', 'idempotency_key' => 'k1'];

    IdemDispositionProbeServer::actingAs($user)->tool(IdemDispositionProbeTool::class, $args)
        ->assertHasErrors(['The reply may have been sent. Check the thread first.']);
    IdemDispositionProbeServer::actingAs($user)->tool(IdemDispositionProbeTool::class, $args)
        ->assertHasErrors(['The reply may have been sent. Check the thread first.']);

    expect(IdemDispositionProbeTool::$runs)->toBe(1)
        ->and(IdempotencyKey::query()->sole()->response_body)->toBe('{"__error":"The reply may have been sent. Check the thread first."}');
});

test('a returned Response error still releases the key', function (): void {
    $user = idemDispositionActor();
    $args = ['mode' => 'error', 'idempotency_key' => 'k1'];

    IdemDispositionProbeServer::actingAs($user)->tool(IdemDispositionProbeTool::class, $args)->assertHasErrors(['plain failure']);
    IdemDispositionProbeServer::actingAs($user)->tool(IdemDispositionProbeTool::class, $args)->assertHasErrors(['plain failure']);

    expect(IdemDispositionProbeTool::$runs)->toBe(2)
        ->and(IdempotencyKey::query()->count())->toBe(0);
});
