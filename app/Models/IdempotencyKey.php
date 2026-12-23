<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HidesQueryValues;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One client-supplied idempotency key and the response it produced, kept for
 * 24 hours so a retried REST request or MCP tool call replays instead of
 * acting twice.
 *
 * @property string $id
 * @property string $scope
 * @property string $key
 * @property string $method
 * @property string $path
 * @property string $request_hash
 * @property string $state
 * @property int|null $response_status
 * @property array<string, string>|null $response_headers
 * @property string|null $response_body
 * @property Carbon $expires_at
 */
#[Table('api_idempotency_keys')]
#[Fillable([
    'scope',
    'key',
    'method',
    'path',
    'request_hash',
    'state',
    'response_status',
    'response_headers',
    'response_body',
    'expires_at',
])]
class IdempotencyKey extends Model
{
    use HasUuids;
    use HidesQueryValues;

    public const string STATE_IN_FLIGHT = 'in_flight';

    public const string STATE_COMPLETED = 'completed';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'response_headers' => 'array',
            'response_status' => 'integer',
            'expires_at' => 'datetime',
        ];
    }
}
