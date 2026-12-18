<?php

use App\Enums\EngagementStatus;
use App\Enums\IdempotencyDisposition;
use App\Http\Middleware\IdempotentRequests;
use App\Http\Middleware\ResolveApiWorkspace;
use App\Models\IdempotencyKey;
use App\Support\SendDisposition;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    $GLOBALS['idempotency_disposition_runs'] = 0;

    Route::middleware(['api', 'auth:api', ResolveApiWorkspace::class, IdempotentRequests::class])
        ->prefix('__idem-disposition')
        ->group(function (): void {
            $respond = fn (int $status, ?IdempotencyDisposition $disposition) => function (Request $request) use ($status, $disposition) {
                $GLOBALS['idempotency_disposition_runs']++;
                if ($disposition instanceof IdempotencyDisposition) {
                    $request->attributes->set(IdempotentRequests::DISPOSITION, $disposition);
                }

                return response()->json(['message' => 'x'], $status);
            };

            Route::post('release-429', $respond(429, IdempotencyDisposition::Release))->name('idem-disposition.release-429');
            Route::post('store-502', $respond(502, IdempotencyDisposition::Store))->name('idem-disposition.store-502');
            Route::post('plain-502', $respond(502, null))->name('idem-disposition.plain-502');
            Route::post('plain-409', $respond(409, null))->name('idem-disposition.plain-409');
        });
});

function idemDispositionPost(string $token, string $path)
{
    return test()->withToken($token)->withHeader('Idempotency-Key', 'k1')->postJson("/__idem-disposition/{$path}", ['a' => 1]);
}

test('Release frees the key even for a 4xx', function (): void {
    [, , $token] = issuedKey();

    idemDispositionPost($token, 'release-429')->assertStatus(429)->assertHeaderMissing('Idempotent-Replayed');
    idemDispositionPost($token, 'release-429')->assertStatus(429)->assertHeaderMissing('Idempotent-Replayed');

    expect($GLOBALS['idempotency_disposition_runs'])->toBe(2)
        ->and(IdempotencyKey::query()->count())->toBe(0);
});

test('Store keeps a 5xx for replay', function (): void {
    [, , $token] = issuedKey();

    idemDispositionPost($token, 'store-502')->assertStatus(502)->assertHeaderMissing('Idempotent-Replayed');
    idemDispositionPost($token, 'store-502')->assertStatus(502)->assertHeader('Idempotent-Replayed', 'true');

    expect($GLOBALS['idempotency_disposition_runs'])->toBe(1);
});

test('no disposition keeps today behaviour', function (): void {
    [, , $token] = issuedKey();

    idemDispositionPost($token, 'plain-502')->assertStatus(502);
    idemDispositionPost($token, 'plain-502')->assertStatus(502)->assertHeaderMissing('Idempotent-Replayed');
    expect($GLOBALS['idempotency_disposition_runs'])->toBe(2);

    idemDispositionPost($token, 'plain-409')->assertStatus(409);
    idemDispositionPost($token, 'plain-409')->assertStatus(409)->assertHeader('Idempotent-Replayed', 'true');
    expect($GLOBALS['idempotency_disposition_runs'])->toBe(3);
});

test('SendDisposition stores ok and possibly sent, releases the rest', function (): void {
    expect(SendDisposition::for(EngagementStatus::Ok, false))->toBe(IdempotencyDisposition::Store)
        ->and(SendDisposition::for(EngagementStatus::Failed, true))->toBe(IdempotencyDisposition::Store)
        ->and(SendDisposition::for(EngagementStatus::Failed, false))->toBe(IdempotencyDisposition::Release)
        ->and(SendDisposition::for(EngagementStatus::RateLimited, false))->toBe(IdempotencyDisposition::Release)
        ->and(SendDisposition::for(EngagementStatus::AuthExpired, false))->toBe(IdempotencyDisposition::Release)
        ->and(SendDisposition::for(EngagementStatus::Unsupported, false))->toBe(IdempotencyDisposition::Release);
});
