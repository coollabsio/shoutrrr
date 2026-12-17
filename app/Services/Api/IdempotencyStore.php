<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Enums\IdempotencyAttemptKind;
use App\Models\IdempotencyKey;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;

/**
 * Claims, completes, and replays idempotency keys for REST requests and MCP
 * tool calls. The unique (scope, key) index makes the first claim win across
 * concurrent workers; a later identical request either replays the stored
 * response or, while the first is still running, is told to retry.
 */
class IdempotencyStore
{
    public const int TTL_HOURS = 24;

    /**
     * How long an in-flight claim holds before it counts as abandoned. A request
     * killed outright (fatal error, OOM, worker restart) never releases its key,
     * so without a lease every retry would get "in progress" until the key
     * expires. Comfortably above the slowest request (video fetches time out
     * at 300 seconds).
     */
    public const int IN_FLIGHT_LEASE_MINUTES = 10;

    public const string MISMATCH_MESSAGE = 'Idempotency-Key was already used with a different request.';

    public const string IN_FLIGHT_MESSAGE = 'A request with this Idempotency-Key is still in progress.';

    public function begin(string $scope, string $key, string $method, string $path, string $requestHash): IdempotencyAttempt
    {
        $record = $this->find($scope, $key);

        if ($record instanceof IdempotencyKey && $record->expires_at->isPast()) {
            $record->delete();
            $record = null;
        }

        if (! $record instanceof IdempotencyKey) {
            try {
                return new IdempotencyAttempt(IdempotencyAttemptKind::Proceed, IdempotencyKey::query()->create([
                    'scope' => $scope,
                    'key' => $key,
                    'method' => $method,
                    'path' => $path,
                    'request_hash' => $requestHash,
                    'state' => IdempotencyKey::STATE_IN_FLIGHT,
                    'expires_at' => now()->addHours(self::TTL_HOURS),
                ]));
            } catch (UniqueConstraintViolationException) {
                // A concurrent request claimed the key first; judge against its row.
                $record = $this->find($scope, $key);

                if (! $record instanceof IdempotencyKey) {
                    return new IdempotencyAttempt(IdempotencyAttemptKind::InFlight);
                }
            }
        }

        if (! hash_equals($record->request_hash, $requestHash)) {
            return new IdempotencyAttempt(IdempotencyAttemptKind::Mismatch, $record);
        }

        if ($record->state === IdempotencyKey::STATE_IN_FLIGHT) {
            return $this->reclaimAbandoned($record)
                ? new IdempotencyAttempt(IdempotencyAttemptKind::Proceed, $record)
                : new IdempotencyAttempt(IdempotencyAttemptKind::InFlight, $record);
        }

        return new IdempotencyAttempt(IdempotencyAttemptKind::Replay, $record);
    }

    public function complete(IdempotencyKey $record, int $status, ?string $contentType, string $body): void
    {
        $record->forceFill([
            'state' => IdempotencyKey::STATE_COMPLETED,
            'response_status' => $status,
            'response_headers' => $contentType === null ? null : ['Content-Type' => $contentType],
            'response_body' => $body,
        ])->save();
    }

    public function release(IdempotencyKey $record): void
    {
        $record->delete();
    }

    /**
     * Fingerprint a request: method, path, and the input with keys sorted at
     * every depth. Uploaded files contribute their content hash, not their
     * temporary path, so the same file hashes the same on a retry.
     *
     * @param  array<array-key, mixed>  $input
     */
    public static function hashRequest(string $method, string $path, array $input): string
    {
        return hash('sha256', strtoupper($method)."\n".trim($path, '/')."\n".json_encode(
            self::canonicalize($input),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }

    private function find(string $scope, string $key): ?IdempotencyKey
    {
        return IdempotencyKey::query()->where('scope', $scope)->where('key', $key)->first();
    }

    private static function canonicalize(mixed $value): mixed
    {
        if ($value instanceof UploadedFile) {
            $path = $value->getRealPath();

            return 'file:'.($path === false ? '' : (string) hash_file('sha256', $path));
        }

        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonicalize(...), $value);
    }

    /**
     * Take over an in-flight claim whose lease has lapsed. The conditional
     * update means only one of several concurrent retries wins it.
     */
    private function reclaimAbandoned(IdempotencyKey $record): bool
    {
        $leaseStart = now()->subMinutes(self::IN_FLIGHT_LEASE_MINUTES);

        if ($record->updated_at === null || $record->updated_at->greaterThan($leaseStart)) {
            return false;
        }

        $claimed = IdempotencyKey::query()
            ->whereKey($record->id)
            ->where('state', IdempotencyKey::STATE_IN_FLIGHT)
            ->where('updated_at', $record->updated_at)
            ->update(['updated_at' => now()]);

        return $claimed === 1;
    }
}
