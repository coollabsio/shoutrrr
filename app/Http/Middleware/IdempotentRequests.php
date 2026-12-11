<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\IdempotencyAttemptKind;
use App\Enums\IdempotencyDisposition;
use App\Models\IdempotencyKey;
use App\Services\Api\IdempotencyStore;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Honors an optional `Idempotency-Key` header on API write routes. The first
 * request with a key runs and its response (anything below 500, unless the route sets DISPOSITION) is stored for
 * 24 hours; a retry with the same key and body replays that response with
 * `Idempotent-Replayed: true`. Runs after ResolveApiWorkspace, so keys are
 * scoped per API key and a revoked key can never replay.
 */
class IdempotentRequests
{
    public const string HEADER = 'Idempotency-Key';

    /** Request attribute a send endpoint sets to an IdempotencyDisposition. */
    public const string DISPOSITION = 'idempotency.disposition';

    public function __construct(private readonly IdempotencyStore $store) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->headers->get(self::HEADER);

        if ($key === null) {
            return $next($request);
        }

        if (preg_match('/^[\x21-\x7E]{1,255}$/', $key) !== 1) {
            return new JsonResponse(['message' => 'The Idempotency-Key header must be 1-255 visible ASCII characters.'], 422);
        }

        $apiKeyId = Context::getHidden('api_key_id');

        if (! is_string($apiKeyId) || $apiKeyId === '') {
            return $next($request);
        }

        $path = $request->path();
        $attempt = $this->store->begin(
            "api_key:{$apiKeyId}",
            $key,
            $request->method(),
            $path,
            IdempotencyStore::hashRequest($request->method(), $path, $request->all()),
        );

        return match ($attempt->kind) {
            IdempotencyAttemptKind::Mismatch => new JsonResponse(['message' => IdempotencyStore::MISMATCH_MESSAGE], 422),
            IdempotencyAttemptKind::InFlight => new JsonResponse(['message' => IdempotencyStore::IN_FLIGHT_MESSAGE], 409, ['Retry-After' => '1']),
            IdempotencyAttemptKind::Replay => $attempt->record instanceof IdempotencyKey ? $this->replay($attempt->record) : $next($request),
            IdempotencyAttemptKind::Proceed => $this->run($request, $next, $attempt->record),
        };
    }

    private function run(Request $request, Closure $next, ?IdempotencyKey $record): Response
    {
        if (! $record instanceof IdempotencyKey) {
            return $next($request);
        }

        try {
            /** @var Response $response */
            $response = $next($request);
        } catch (Throwable $e) {
            $this->store->release($record);

            throw $e;
        }

        $disposition = $request->attributes->get(self::DISPOSITION);

        $release = $disposition instanceof IdempotencyDisposition
            ? $disposition === IdempotencyDisposition::Release
            : $response->getStatusCode() >= 500;

        if ($release) {
            $this->store->release($record);

            return $response;
        }

        $this->store->complete(
            $record,
            $response->getStatusCode(),
            $response->headers->get('Content-Type'),
            (string) $response->getContent(),
        );

        return $response;
    }

    private function replay(IdempotencyKey $record): Response
    {
        $headers = [...($record->response_headers ?? []), 'Idempotent-Replayed' => 'true'];

        return new Response((string) $record->response_body, $record->response_status ?? 200, $headers);
    }
}
