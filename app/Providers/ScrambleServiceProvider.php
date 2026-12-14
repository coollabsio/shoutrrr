<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\IdempotentRequests;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the auto-generated OpenAPI document for the public `/api/v1` HTTP API:
 * relocates the JSON spec route to `/api/v1/openapi.json` (the docs UI stays at
 * Scramble's default `/docs/api`), declares bearer-token auth as the default
 * security scheme for every documented operation, describes the cross-cutting
 * conventions (idempotency, rate limits, readiness), and adds the optional
 * `Idempotency-Key` header to every write operation that honours it.
 */
class ScrambleServiceProvider extends ServiceProvider
{
    public const string DESCRIPTION = <<<'MD'
        Every request authenticates with an API key as a bearer token. Keys are scoped to one workspace.

        **Rate limits.** 60 requests per minute per key. Every response carries `X-RateLimit-Limit` and `X-RateLimit-Remaining`; a `429` also carries `Retry-After`.

        **Idempotency.** Write endpoints accept an optional `Idempotency-Key` header (1-255 visible ASCII characters), except creating a share link, creating a webhook and rotating a webhook's secret, whose responses carry a secret that is never stored. Retrying with the same key and the same body returns the original response with `Idempotent-Replayed: true` instead of acting twice. Reusing a key with a different body returns `422`; retrying while the first request is still running returns `409` (a request that never finished frees its key after 10 minutes). Keys last 24 hours.

        **Readiness.** Post responses include a `readiness` block (`publishable`, `issues`, `blocked` with a per-account `message`). `GET /posts/{id}/check` returns it alone. Scheduling, queueing and publishing refuse a post that could not publish with `422`, an unsubscribed workspace with `402`, and publishing a post that is already publishing or published with `409`.

        **Sending replies and messages.** A send that may have reached the platform is stored and replayed for its `Idempotency-Key`; check the thread before retrying with a new key.
        MD;

    public function boot(): void
    {
        Scramble::configure()
            ->expose(ui: 'docs/api', document: 'api/v1/openapi.json')
            ->withDocumentTransformers(function (OpenApi $openApi): void {
                $openApi->secure(SecurityScheme::http('bearer'));
                $openApi->info->description = self::DESCRIPTION;
            })
            ->withOperationTransformers(function (Operation $operation, RouteInfo $routeInfo): void {
                if (! in_array(IdempotentRequests::class, $routeInfo->route->gatherMiddleware(), true)) {
                    return;
                }

                $operation->addParameters([
                    Parameter::make('Idempotency-Key', 'header')
                        ->setSchema(Schema::fromType(new StringType))
                        ->description('Optional. Reuse the same key to retry this request safely; a repeat returns the original response instead of acting twice.'),
                ]);
            });
    }
}
