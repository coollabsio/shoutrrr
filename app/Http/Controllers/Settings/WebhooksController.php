<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Enums\WebhookEvent;
use App\Exceptions\WebhookActionRefused;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Webhooks\WebhookManager;
use App\Support\InstanceSettings;
use App\Support\WebhookDeliveryView;
use App\Support\WebhookView;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\Support\Header;

/**
 * The settings page for a workspace's webhooks and their delivery log. The
 * chosen webhook, the log's filter and page, and the opened delivery are in the
 * query string.
 */
class WebhooksController extends Controller
{
    private const string SECRET_FLASH = 'flash.webhookSecret';

    public function __construct(
        private readonly WebhookManager $webhooks,
        private readonly InstanceSettings $settings,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Webhook::class);

        $webhookId = $this->queryString($request, 'webhook');
        $selected = $webhookId === null ? null : $this->webhooks->find($webhookId);

        // An open page keeps refreshing after someone else deleted its webhook, so only a visit is an error.
        abort_if($webhookId !== null && $selected === null && ! $request->hasHeader(Header::PARTIAL_COMPONENT), 404);

        return Inertia::render('settings/workspace/webhooks', [
            'webhooks' => fn (): array => $this->webhooks->list()->map(fn (Webhook $webhook): array => WebhookView::make($webhook))->values()->all(),
            'events' => fn (): array => $this->events(),
            'limit' => (int) config('webhooks.max_per_workspace'),
            'selectedWebhookId' => $selected?->id,
            'deliveries' => fn (): ?array => $selected === null ? null : $this->deliveries($request, $selected),
            'delivery' => fn (): ?array => $selected === null ? null : $this->delivery($request, $selected),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Webhook::class);
        $validated = $request->validate(WebhookManager::rules(creating: true));

        /** @var User $user */
        $user = $request->user();

        [$webhook, $secret] = $this->webhooks->create((string) Context::get('workspace_id'), $user, $validated);

        return $this->toLog($webhook)
            ->with(self::SECRET_FLASH, $secret)
            ->with('success', 'Webhook added. Copy its secret now.');
    }

    public function update(Request $request, string $webhook): RedirectResponse
    {
        $webhook = $this->findOrFail($webhook);
        $this->authorize('update', $webhook);
        $validated = $request->validate(WebhookManager::rules(creating: false));

        $this->webhooks->update($webhook, $validated);

        return $this->toLog($webhook)->with('success', match (true) {
            ! isset($validated['enabled']) => 'Webhook saved.',
            $webhook->isEnabled() => 'Webhook turned on.',
            default => 'Webhook turned off.',
        });
    }

    public function destroy(string $webhook): RedirectResponse
    {
        $webhook = $this->findOrFail($webhook);
        $this->authorize('delete', $webhook);

        $webhook->delete();

        // Not the log: it goes with the webhook.
        return to_route('settings.workspace.webhooks')->with('success', 'Webhook deleted.');
    }

    public function rotateSecret(string $webhook): RedirectResponse
    {
        $webhook = $this->findOrFail($webhook);
        $this->authorize('update', $webhook);

        return $this->toLog($webhook)
            ->with(self::SECRET_FLASH, $this->webhooks->rotateSecret($webhook))
            ->with('success', 'Secret rotated. Copy the new one now.');
    }

    public function test(string $webhook): RedirectResponse
    {
        $webhook = $this->findOrFail($webhook);
        $this->authorize('update', $webhook);

        // Without the filter and page that were open, which could hide the test.
        return $this->send(
            $this->toLog($webhook),
            fn (): WebhookDelivery => $this->webhooks->sendTest($webhook),
            'Test on its way. The result shows up in the log.',
        );
    }

    public function resend(string $webhook, string $delivery): RedirectResponse
    {
        $webhook = $this->findOrFail($webhook);
        $this->authorize('update', $webhook);
        $delivery = $this->webhooks->findDelivery($webhook, $delivery) ?? abort(404);

        return $this->send(
            back(),
            fn (): WebhookDelivery => $this->webhooks->resend($delivery),
            'Resending. The result shows up in the log.',
        );
    }

    private function findOrFail(string $id): Webhook
    {
        // Before the lookup, so without the permission a wrong id looks the same as a right one.
        $this->authorize('viewAny', Webhook::class);

        return $this->webhooks->find($id) ?? abort(404);
    }

    /**
     * Not back(): the log that is open may be one of a webhook that someone else
     * deleted, and a 404 there would lose a new secret.
     */
    private function toLog(Webhook $webhook): RedirectResponse
    {
        return to_route('settings.workspace.webhooks', ['webhook' => $webhook->id]);
    }

    /**
     * @param  Closure(): WebhookDelivery  $send
     */
    private function send(RedirectResponse $redirect, Closure $send, string $success): RedirectResponse
    {
        try {
            $delivery = $send();
        } catch (WebhookActionRefused $e) {
            return $redirect->with('error', $e->getMessage());
        }

        return $delivery->wasNotQueued()
            ? $redirect->with('error', $delivery->error.' Nothing was sent, so try again in a moment.')
            : $redirect->with('success', $success);
    }

    /**
     * Every event a webhook can ask for. One that this server never sends is
     * marked unavailable.
     *
     * @return list<array{value: string, label: string, available: bool, note: ?string}>
     */
    private function events(): array
    {
        return array_map(function (WebhookEvent $event): array {
            [$available, $note] = match ($event) {
                WebhookEvent::CommentReceived => $this->settings->engagementEnabled()
                    ? [true, 'Not instant. New posts are checked about every 30 minutes, older ones less often.']
                    : [false, 'Comments are turned off on this server.'],
                WebhookEvent::MessageReceived => $this->settings->messagesEnabled()
                    ? [true, 'Not instant. Checked every 15 to 30 minutes.']
                    : [false, 'Direct messages are turned off on this server.'],
                default => [true, null],
            };

            return ['value' => $event->value, 'label' => $event->label(), 'available' => $available, 'note' => $note];
        }, WebhookEvent::subscribable());
    }

    /**
     * @return array{data: list<array<string, mixed>>, next_cursor: string|null, has_more: bool}
     */
    private function deliveries(Request $request, Webhook $webhook): array
    {
        // Ignores what makes no sense, as in an old link. The usual redirect back could lead here again, without end.
        $rules = Arr::only(WebhookManager::deliveryListRules(), ['status', 'cursor']);
        $filters = Arr::only(Validator::make($request->query(), $rules)->valid(), array_keys($rules));

        try {
            return $this->webhooks->deliveries($webhook, $filters);
        } catch (ValidationException) {
            // The cursor is from somewhere else.
            return $this->webhooks->deliveries($webhook, Arr::except($filters, 'cursor'));
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function delivery(Request $request, Webhook $webhook): ?array
    {
        $id = $this->queryString($request, 'delivery');
        $delivery = $id === null ? null : $this->webhooks->findDelivery($webhook, $id);

        return $delivery === null ? null : WebhookDeliveryView::make($delivery, withBody: true);
    }

    private function queryString(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
