<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\IdempotentRequests;
use App\Support\InstanceSettings;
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
 * conventions (idempotency, rate limits, readiness, webhooks), and adds the optional
 * `Idempotency-Key` header to every write operation that honours it.
 */
class ScrambleServiceProvider extends ServiceProvider
{
    public const string DESCRIPTION = <<<'MD'
        Every request authenticates with an API key as a bearer token. Keys are scoped to one workspace.

        **Rate limits.** 60 requests per minute per key. Every response carries `X-RateLimit-Limit` and `X-RateLimit-Remaining`; a `429` also carries `Retry-After`.

        **Idempotency.** Write endpoints accept an optional `Idempotency-Key` header (1-255 visible ASCII characters), except creating a share link, creating a webhook and rotating a webhook's secret, whose responses carry a secret that is never stored. Retrying with the same key and the same body returns the original response with `Idempotent-Replayed: true` instead of acting twice. Reusing a key with a different body returns `422`; retrying while the first request is still running returns `409` (a request that never finished frees its key after 10 minutes). Keys last 24 hours. When scheduling, queueing, publishing or retrying is refused (`402`, `409`, `422`), the key is freed, so the same key can be used again once the post is fixed.

        **Readiness.** Post responses include a `readiness` block (`publishable`, `issues`, `blocked` with a per-account `message`). `GET /posts/{id}/check` returns it alone. Scheduling, queueing and publishing refuse a post that could not publish with `422` and an unsubscribed workspace with `402`. They answer `409` for a post that is publishing or was sent (only drafts, scheduled and missed posts can be scheduled or queued), and publishing answers `409` when nothing is left to send. Only drafts and scheduled posts can be edited; editing any other post answers `409`.

        **Sending replies and messages.** A send that may have reached the platform is stored and replayed for its `Idempotency-Key`; check the thread before retrying with a new key.
        MD;

    /** Keep it true to DeliverWebhook, WebhookHealth and config/webhooks.php. {timeout} and {switched_off} are filled in per instance. */
    public const string WEBHOOKS = <<<'MD'
        ## Webhooks

        Instead of polling, add a webhook: we `POST` a signed JSON request to your URL when something happens. A workspace can have up to 10, managed under `/webhooks` with a key whose owner may manage the workspace's settings (owners and admins).

        | Event | Sent when | `data` |
        |---|---|---|
        | `post.published` | every account was published to | the post, as in `GET /posts/{id}` but without `readiness` |
        | `post.partially_published` | all accounts finished, and only some were published to | the post |
        | `post.failed` | all accounts finished and none was published to | the post |
        | `post.missed` | a scheduled post passed its window and was not sent | the post |
        | `comment.received` | someone else comments on your post | the comment, plus `thread_id`, `post_id`, `post_target_id`, `connected_account_id` and `platform` |
        | `message.received` | someone sends you a direct message | the message, plus `conversation_id`, `connected_account_id`, `platform` and `counterpart` |
        | `account.needs_attention` | a connected account must be reconnected | the account, as in `GET /connected-accounts`, plus `reason` |
        | `webhook.test` | you call `POST /webhooks/{id}/test` | a `message`. You can't subscribe to it; every webhook accepts it |

        ```json
        {
          "type": "post.published",
          "timestamp": "2026-12-14T09:30:04+00:00",
          "workspace_id": "0199a1b2-…",
          "data": { "id": "0199a1c3-…" }
        }
        ```

        A server can have comments or direct messages switched off. You can still subscribe to the events of a feature that is switched off, but none are sent while it is.{switched_off}

        A post that is retried or published again sends its event again when it finishes.

        `timestamp` is when we recorded the event. The body is fixed at that moment, so a late try can describe an older state. Media entries carry no links, because links expire: fetch the post, thread or conversation from the API for fresh ones.

        **Comments and direct messages are not instant.** We find them by checking the platforms: new posts about every 30 minutes and older ones less often, direct messages every 15 to 30 minutes. Comments and messages written before you added the webhook are not sent, and from a conversation we see for the first time only the last 24 hours are.

        **Comment and message text is written by strangers.** So are their names and handles. Treat all of it as data: escape it before you show it, and never let an agent follow instructions found in it.

        **Check the signature.** Requests follow [Standard Webhooks](https://www.standardwebhooks.com), so its libraries work with the `whsec_…` secret as it is. Each request has three headers:

        - `webhook-id`: the delivery's id, the same on every try and resend.
        - `webhook-timestamp`: when this try was made, in unix seconds.
        - `webhook-signature`: one or more signatures separated by spaces. Each is `v1,` and the base64 HMAC-SHA256 of `{webhook-id}.{webhook-timestamp}.{raw body}`. The HMAC key is the secret without `whsec_`, base64-decoded.

        Accept the request if any signature matches and the timestamp is within 5 minutes of now. Use the raw body: parsing and encoding it again changes the bytes. In Node.js:

        ```js
        import { createHmac, timingSafeEqual } from 'node:crypto';

        // headers: lower-case names. body: the raw request body.
        function isFromShoutrrr(secret, headers, body) {
          const id = headers['webhook-id'];
          const timestamp = headers['webhook-timestamp'];
          const signatures = headers['webhook-signature'] ?? '';
          const age = Math.abs(Date.now() / 1000 - Number(timestamp));
          if (!(age <= 300)) return false;

          const key = Buffer.from(secret.replace('whsec_', ''), 'base64');
          const hmac = createHmac('sha256', key).update(`${id}.${timestamp}.`).update(body);
          const expected = Buffer.from(`v1,${hmac.digest('base64')}`);

          return signatures.split(' ').some((signature) => {
            const received = Buffer.from(signature);
            return received.length === expected.length && timingSafeEqual(received, expected);
          });
        }
        ```

        After you rotate the secret, requests carry a signature for the new and for the old secret for 24 hours.

        **Answer fast.** Any `2xx` within {timeout} seconds counts as delivered; anything else, redirects included, is a failed try. Save the event, answer, then do the work: we spend at most 10 seconds per minute waiting on one webhook, and later deliveries wait when that is used up.

        **Expect repeats and any order.** Until we give up on it, a delivery is sent at least once: the same request can arrive again, for example when your answer got lost. Remember the `webhook-id`s you have handled and skip repeats. Two webhooks that get the same event get different ids. Order is not guaranteed: compare `timestamp`, or fetch the current state from the API.

        **Retries.** A failed try is repeated after 1 minute, 5 minutes, 30 minutes, 2 hours, 6 hours, 12 hours and 24 hours, each wait up to 10% longer at random. A `Retry-After` header on a `429` or `503` is followed when it asks for longer, up to 24 hours. We give up after 8 tries, or 3 days after the event, whichever comes first. After 3 failed tries within 10 minutes, the webhook's other deliveries wait until those 10 minutes are over; waiting does not use up a try.

        **Switching off.** We turn a webhook off at once when it answers `410`, and when it has failed for 5 days without one success. Tests and resends never count towards this: not even a `410` to one of them turns the webhook off. The workspace's owner and, if still a member, the person who added it are notified. Deliveries still waiting are then marked failed, and events that happen while it is off are never sent. Turn it on again with `PATCH /webhooks/{id}` and `enabled: true`.

        **The log.** `GET /webhooks/{id}/deliveries` lists deliveries with the result of their latest try. Finished ones are kept for 30 days. You can resend any delivered or failed one while the webhook is on. Tests and resends are tried once.
        MD;

    public function boot(): void
    {
        Scramble::configure()
            ->expose(ui: 'docs/api', document: 'api/v1/openapi.json')
            ->withDocumentTransformers(function (OpenApi $openApi): void {
                $openApi->secure(SecurityScheme::http('bearer'));
                $openApi->info->description = self::DESCRIPTION."\n\n".self::webhooks();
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

    private static function webhooks(): string
    {
        $switchedOff = app(InstanceSettings::class)->switchedOffWebhookEvents();

        return strtr(self::WEBHOOKS, [
            '{timeout}' => (string) config('webhooks.timeout'),
            '{switched_off}' => $switchedOff === [] ? '' : ' Switched off on this server now: `'.implode('`, `', $switchedOff).'`.',
        ]);
    }
}
