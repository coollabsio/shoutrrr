<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookDisabledReason;
use App\Enums\WebhookEvent;
use App\Exceptions\WebhookActionRefused;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\Workspace;
use App\Support\ApiCursor;
use App\Support\UuidKey;
use App\Support\WebhookDeliveryView;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The rules for managing a workspace's webhooks, shared by the settings page,
 * the REST API and MCP. Callers check the permission and validate the input;
 * lookups fail closed without a workspace in Context.
 *
 * Deliveries keep running while someone edits, so state is changed with
 * conditional updates or under a row lock, never from the loaded model.
 */
final readonly class WebhookManager
{
    public const int DEFAULT_LIMIT = 25;

    private const int OLD_SECRET_HOURS = 24;

    /** A test runs once, so after this long a waiting one has lost its queue job. */
    private const int TEST_LOST_AFTER_MINUTES = 15;

    public function __construct(
        private WebhookSender $sender,
        private WebhookHealth $health,
        private WebhookDispatcher $dispatcher,
    ) {}

    /**
     * Input rules for a webhook. On update, a field that isn't sent isn't changed.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $creating): array
    {
        $presence = $creating ? ['required'] : ['sometimes', 'required'];
        $events = array_map(static fn (WebhookEvent $event): string => $event->value, WebhookEvent::subscribable());

        return [
            'name' => [...$presence, 'string', 'max:100'],
            'url' => [...$presence, 'string', 'max:2048'],
            'events' => [...$presence, 'array', 'min:1'],
            'events.*' => ['required', 'string', 'distinct', Rule::in($events)],
            ...($creating ? [] : ['enabled' => [...$presence, 'boolean']]),
        ];
    }

    /**
     * Trim what a person typed and make `enabled` a real boolean (the rule accepts 1 and "1"). Everything that reads a webhook's input does it
     * first, so the URL that is compared, confirmed and stored is one string.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function normalize(array $input): array
    {
        foreach (['name', 'url'] as $field) {
            if (isset($input[$field]) && is_string($input[$field])) {
                $input[$field] = trim($input[$field]);
            }
        }

        if (isset($input['enabled'])) {
            $input['enabled'] = filter_var($input['enabled'], FILTER_VALIDATE_BOOLEAN);
        }

        return $input;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function deliveryListRules(): array
    {
        return [
            'status' => ['nullable', Rule::enum(WebhookDeliveryStatus::class)],
            'event' => ['nullable', Rule::enum(WebhookEvent::class)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cursor' => ['nullable', 'string'],
        ];
    }

    /**
     * A webhook by id in the current workspace, or null.
     */
    public function find(string $id): ?Webhook
    {
        $workspaceId = $this->workspaceId();

        return $workspaceId === null ? null : UuidKey::find($this->inWorkspace($workspaceId), $id);
    }

    /**
     * One of the webhook's deliveries by id, or null.
     */
    public function findDelivery(Webhook $webhook, string $id): ?WebhookDelivery
    {
        $workspaceId = $this->workspaceId();

        if ($workspaceId === null) {
            return null;
        }

        $deliveries = WebhookDelivery::withoutGlobalScopes()
            ->where('workspace_id', $workspaceId)
            ->where('webhook_id', $webhook->id);

        return UuidKey::find($deliveries, $id);
    }

    /**
     * The current workspace's webhooks, newest first. Never paged: a workspace has at most a few.
     *
     * @return Collection<int, Webhook>
     */
    public function list(): Collection
    {
        $workspaceId = $this->workspaceId();

        if ($workspaceId === null) {
            return new Collection;
        }

        return $this->inWorkspace($workspaceId)->orderByDesc('created_at')->orderByDesc('id')->get();
    }

    /**
     * Add a webhook. Returns it with its signing secret, which is shown only here.
     *
     * @param  array<string, mixed>  $input  validated input
     * @return array{0: Webhook, 1: string}
     *
     * @throws ValidationException when the URL may not be called or the workspace has its limit of webhooks
     */
    public function create(string $workspaceId, User $creator, array $input): array
    {
        $input = self::normalize($input);

        // Checked here too, so a full workspace can't make us look up hosts.
        $this->assertCanCreate($workspaceId, $input['url']);

        $secret = WebhookSigner::newSecret();

        $webhook = DB::transaction(function () use ($workspaceId, $creator, $input, $secret): Webhook {
            // Two people adding at once wait for each other here, so neither counts the same rows.
            $this->lock(Workspace::query()->whereKey($workspaceId));

            $this->assertBelowLimit($workspaceId);

            return Webhook::create([
                'workspace_id' => $workspaceId,
                'created_by_user_id' => $creator->id,
                'name' => $input['name'],
                'url' => $input['url'],
                'events' => array_values($input['events']),
                'secret' => $secret,
            ]);
        });

        return [$webhook, $secret];
    }

    /**
     * Change the fields that were sent. Turning a webhook on, or giving it a new
     * URL, forgets its failures; what failed while it was off isn't sent later.
     *
     * @param  array<string, mixed>  $input  validated input
     *
     * @throws ValidationException when a new URL may not be called
     */
    public function update(Webhook $webhook, array $input): Webhook
    {
        $input = self::normalize($input);
        $newUrl = ($input['url'] ?? $webhook->url) === $webhook->url ? null : $input['url'];
        $enabled = $input['enabled'] ?? null;

        if ($newUrl !== null) {
            $this->assertAllowedUrl($newUrl);
        }

        if (isset($input['events'])) {
            $input['events'] = array_values($input['events']);
        }

        $startsClean = DB::transaction(function () use ($webhook, $input, $newUrl, $enabled): bool {
            // Saves only the fields that differ, so it can't write back state a delivery has changed since.
            $webhook->fill(Arr::only($input, ['name', 'events']))->save();

            if ($newUrl !== null) {
                $this->row($webhook)->update(['url' => $newUrl, 'first_failed_at' => null]);
            }

            if ($enabled === false) {
                $this->health->disable($webhook, WebhookDisabledReason::Manual);
            }

            $turnedOn = $enabled === true && $this->row($webhook)->whereNotNull('disabled_at')->update([
                'disabled_at' => null,
                'disabled_reason' => null,
                'first_failed_at' => null,
            ]) === 1;

            return $turnedOn || $newUrl !== null;
        });

        if ($startsClean) {
            $this->health->liftHold($webhook);
        }

        return $webhook->refresh();
    }

    /**
     * Replace the signing secret and return the new one, which is shown only
     * here. The old one keeps signing for a day, so receivers can switch over,
     * unless it can't be read any more because the server's APP_KEY was changed.
     */
    public function rotateSecret(Webhook $webhook): string
    {
        $secret = WebhookSigner::newSecret();

        DB::transaction(function () use ($webhook, $secret): void {
            $this->lock($this->row($webhook));

            // Read under the lock: the loaded model may hold a secret someone else has replaced.
            $current = $this->row($webhook)->firstOrFail();
            $oldSecret = rescue(fn (): string => $current->secret, report: false);
            $current->fill([
                'previous_secret' => $oldSecret,
                'previous_secret_expires_at' => $oldSecret === null ? null : now()->addHours(self::OLD_SECRET_HOURS),
                'secret' => $secret,
            ]);

            // Not save(): to find what changed it decrypts the old values, which may be unreadable.
            $this->row($webhook)->update(Arr::only($current->getAttributes(), ['previous_secret', 'previous_secret_expires_at', 'secret']));
        });

        $webhook->refresh();

        return $secret;
    }

    /**
     * Queue a `webhook.test` delivery, whatever the webhook subscribes to. One at
     * a time: a second test says nothing the first won't. A test still waiting after
     * TEST_LOST_AFTER_MINUTES is marked lost instead of blocking the next one.
     *
     * @throws WebhookActionRefused while the webhook is off or its last test is still waiting
     */
    public function sendTest(Webhook $webhook): WebhookDelivery
    {
        $delivery = DB::transaction(function () use ($webhook): WebhookDelivery {
            $this->lockSwitchedOn($webhook->id);

            $waitingTests = fn (): Builder => WebhookDelivery::withoutGlobalScopes()
                ->where('webhook_id', $webhook->id)
                ->where('event', WebhookEvent::Test)
                ->where('status', WebhookDeliveryStatus::Pending);

            // A test runs once, so one still waiting this long has lost its job.
            $waitingTests()->where('updated_at', '<', now()->subMinutes(self::TEST_LOST_AFTER_MINUTES))->update([
                'status' => WebhookDeliveryStatus::Failed,
                'error' => WebhookDelivery::ERROR_LOST,
                'next_attempt_at' => null,
            ]);

            $isWaiting = $waitingTests()->exists();

            if ($isWaiting) {
                throw WebhookActionRefused::testAlreadyWaiting();
            }

            return $this->dispatcher->store($webhook, WebhookEvent::Test, ['message' => 'This is a test from Shoutrrr.']);
        });

        $this->dispatcher->push($delivery, manual: true);

        return $delivery;
    }

    /**
     * Refuse a resend that resend() would refuse, without changing anything, so a
     * caller can say no before asking anyone to approve it. resend() still decides.
     *
     * @throws WebhookActionRefused while the webhook is off or the delivery is still waiting
     */
    public function assertCanResend(Webhook $webhook, WebhookDelivery $delivery): void
    {
        if (! $webhook->refresh()->isEnabled()) {
            throw WebhookActionRefused::turnedOff();
        }

        if ($delivery->refresh()->status === WebhookDeliveryStatus::Pending) {
            throw WebhookActionRefused::alreadyWaiting();
        }
    }

    /**
     * Send a finished delivery again: same id, same body, same row. The result of
     * its last attempt is cleared, but `attempts` keeps counting.
     *
     * @throws WebhookActionRefused while the webhook is off or the delivery is still waiting
     */
    public function resend(WebhookDelivery $delivery): WebhookDelivery
    {
        $claim = [
            'status' => WebhookDeliveryStatus::Pending,
            // A new run retires every job queued for this delivery before.
            'run_id' => (string) Str::uuid(),
            'next_attempt_at' => null,
            'delivered_at' => null,
            'response_code' => null,
            'response_excerpt' => null,
            'error' => null,
            'duration_ms' => null,
        ];

        DB::transaction(function () use ($delivery, $claim): void {
            $this->lockSwitchedOn($delivery->webhook_id);

            // One statement claims the row, so of two clicks only one queues a job.
            $claimed = WebhookDelivery::withoutGlobalScopes()
                ->whereKey($delivery->id)
                ->where('status', '!=', WebhookDeliveryStatus::Pending)
                ->update($claim);

            if ($claimed === 0) {
                throw WebhookActionRefused::alreadyWaiting();
            }
        });

        $delivery->forceFill($claim)->syncOriginalAttributes(array_keys($claim));
        $this->dispatcher->push($delivery, manual: true);

        return $delivery;
    }

    /**
     * One page of a webhook's deliveries, newest first (keyset on `created_at`
     * then `id`), without what was sent or answered.
     *
     * @param  array<string, mixed>  $input  validated input
     * @return array{data: list<array<string, mixed>>, next_cursor: string|null, has_more: bool}
     *
     * @throws ValidationException on a cursor this list did not issue
     */
    public function deliveries(Webhook $webhook, array $input): array
    {
        $cursor = $input['cursor'] ?? null;

        $page = WebhookDelivery::withoutGlobalScopes()
            ->where('workspace_id', $webhook->workspace_id)
            ->where('webhook_id', $webhook->id)
            ->when($input['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($input['event'] ?? null, fn (Builder $query, string $event) => $query->where('event', $event))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(
                (int) ($input['limit'] ?? null ?: self::DEFAULT_LIMIT),
                // Bodies can be large, so they aren't read for a list.
                ['id', 'webhook_id', 'event', 'status', 'attempts', 'response_code', 'error', 'duration_ms', 'next_attempt_at', 'delivered_at', 'created_at'],
                'cursor',
                ApiCursor::check(is_string($cursor) ? $cursor : null, ['created_at' => ApiCursor::TIMESTAMP, 'id' => ApiCursor::UUID]),
            );

        return [
            'data' => array_values(array_map(static fn (WebhookDelivery $delivery): array => WebhookDeliveryView::make($delivery), $page->items())),
            'next_cursor' => $page->nextCursor()?->encode(),
            'has_more' => $page->hasMorePages(),
        ];
    }

    /**
     * The checks that decide whether a webhook may be added at all: the
     * workspace's limit, then the URL. Callers that ask for confirmation make
     * them first, so nobody approves what would be refused.
     *
     * @throws ValidationException
     */
    public function assertCanCreate(string $workspaceId, string $url): void
    {
        $this->assertBelowLimit($workspaceId);
        $this->assertAllowedUrl($url);
    }

    /**
     * Events of the webhook's deliveries that are still waiting to be sent, test
     * events left out, each once.
     *
     * @return list<string>
     */
    public function waitingEvents(Webhook $webhook): array
    {
        $events = WebhookDelivery::withoutGlobalScopes()
            ->where('webhook_id', $webhook->id)
            ->where('status', WebhookDeliveryStatus::Pending)
            ->where('event', '!=', WebhookEvent::Test)
            ->distinct()
            ->orderBy('event')
            ->pluck('event');

        return array_values($events->map(static fn (WebhookEvent $event): string => $event->value)->all());
    }

    /**
     * Whether sending this delivery again would send an event the webhook no
     * longer asks for (a test is always fine).
     */
    public function isOutsideSubscription(Webhook $webhook, WebhookDelivery $delivery): bool
    {
        return $delivery->event !== WebhookEvent::Test && ! in_array($delivery->event->value, $webhook->events, true);
    }

    /**
     * @throws ValidationException
     */
    private function assertBelowLimit(string $workspaceId): void
    {
        $max = (int) config('webhooks.max_per_workspace');

        if (Webhook::withoutGlobalScopes()->where('workspace_id', $workspaceId)->count() >= $max) {
            throw ValidationException::withMessages(['name' => "A workspace can have up to {$max} webhooks."]);
        }
    }

    /**
     * @throws ValidationException
     */
    public function assertAllowedUrl(string $url): void
    {
        try {
            $this->sender->assertAllowedUrl($url);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['url' => $e->getMessage()]);
        }
    }

    private function workspaceId(): ?string
    {
        $workspaceId = Context::get('workspace_id');

        return is_string($workspaceId) && $workspaceId !== '' ? $workspaceId : null;
    }

    /**
     * Keep a webhook switched on for the rest of the open transaction, as its first
     * statement. Whatever changes a webhook and its deliveries together locks the
     * webhook first, as switching off does: MySQL deadlocks when two orders meet.
     *
     * @throws WebhookActionRefused when it is off
     */
    private function lockSwitchedOn(string $webhookId): void
    {
        $webhook = Webhook::withoutGlobalScopes()->whereKey($webhookId);

        $this->lock($webhook);

        if (! $webhook->whereNull('disabled_at')->exists()) {
            throw WebhookActionRefused::turnedOff();
        }
    }

    /**
     * @return Builder<Webhook>
     */
    private function inWorkspace(string $workspaceId): Builder
    {
        return Webhook::withoutGlobalScopes()->where('workspace_id', $workspaceId)->with([
            'creator',
            // For WebhookView, which says whether they are still a member.
            'creator.workspaceMemberships' => fn (Relation $memberships) => $memberships->where('workspace_id', $workspaceId),
        ]);
    }

    /**
     * @return Builder<Webhook>
     */
    private function row(Webhook $webhook): Builder
    {
        return Webhook::withoutGlobalScopes()->whereKey($webhook->id);
    }

    /**
     * Take a row's lock for the rest of the open transaction, as its first
     * statement. It is a write for the reason given on Post::lockRow().
     *
     * @param  Builder<Webhook>|Builder<Workspace>  $row
     */
    private function lock(Builder $row): void
    {
        $row->toBase()->update(['updated_at' => DB::raw('updated_at')]);
    }
}
