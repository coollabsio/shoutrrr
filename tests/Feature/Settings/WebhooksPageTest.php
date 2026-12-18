<?php

declare(strict_types=1);

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEvent;
use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\Workspace;
use App\Support\InstanceSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    fakeDns([
        'hooks.example.com' => ['93.184.216.34'],
        'internal.example.com' => ['10.0.0.5'],
    ]);
    Queue::fake();
});

const WEBHOOK_PAGE = '/settings/workspace/webhooks';

const WEBHOOK_PAGE_ROUTES = [
    'page' => ['GET', ''],
    'store' => ['POST', ''],
    'update' => ['PATCH', '/{webhook}'],
    'destroy' => ['DELETE', '/{webhook}'],
    'rotate-secret' => ['POST', '/{webhook}/rotate-secret'],
    'test' => ['POST', '/{webhook}/test'],
    'resend' => ['POST', '/{webhook}/deliveries/{delivery}/resend'],
];

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function webhookFormInput(array $overrides = []): array
{
    return ['name' => 'n8n', 'url' => 'https://hooks.example.com/in?key=1', 'events' => ['post.published', 'post.failed'], ...$overrides];
}

function callWebhookPageRoute(string $method, string $path, string $webhookId, string $deliveryId): TestResponse
{
    return test()->call(
        $method,
        WEBHOOK_PAGE.strtr($path, ['{webhook}' => $webhookId, '{delivery}' => $deliveryId]),
        $method === 'GET' ? [] : webhookFormInput(),
    );
}

function actingInWebhookWorkspace(WorkspaceRole $role): Workspace
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $workspace->members()->create(['user_id' => $user->id, 'role' => $role->value]);
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    test()->actingAs($user);

    return $workspace;
}

test('the route dataset covers every route of the page', function (): void {
    $registered = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => Str::startsWith($route->uri(), ltrim(WEBHOOK_PAGE, '/')))
        ->map(fn ($route): string => $route->methods()[0].' '.Str::after('/'.$route->uri(), WEBHOOK_PAGE))
        ->sort()->values()->all();

    expect($registered)->toBe(collect(WEBHOOK_PAGE_ROUTES)->map(fn (array $route): string => implode(' ', $route))->sort()->values()->all());
});

test('owners and admins can use every route', function (string $method, string $path, WorkspaceRole $role): void {
    $webhook = Webhook::factory()->create(['workspace_id' => actingInWebhookWorkspace($role)->id]);
    $delivery = WebhookDelivery::factory()->failed()->create(['webhook_id' => $webhook->id]);

    $response = callWebhookPageRoute($method, $path, $webhook->id, $delivery->id)->assertSessionHasNoErrors();

    $method === 'GET'
        ? $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/workspace/webhooks')
            ->has('webhooks', 1)
            ->where('webhooks.0.id', $webhook->id)
            ->where('limit', 10)
            ->where('selectedWebhookId', null)
            ->where('deliveries', null)
            ->where('delivery', null))
        : $response->assertRedirect()->assertSessionMissing('error')->assertSessionHas('success');
})->with(WEBHOOK_PAGE_ROUTES)->with([WorkspaceRole::Owner, WorkspaceRole::Admin]);

test('members get 403 on every route, whether or not the webhook exists', function (string $method, string $path): void {
    $webhook = Webhook::factory()->create(['workspace_id' => actingInWebhookWorkspace(WorkspaceRole::Member)->id]);
    $delivery = WebhookDelivery::factory()->failed()->create(['webhook_id' => $webhook->id]);

    callWebhookPageRoute($method, $path, $webhook->id, $delivery->id)->assertForbidden();
    callWebhookPageRoute($method, $path, (string) Str::uuid(), (string) Str::uuid())->assertForbidden();

    expect(Webhook::withoutGlobalScopes()->sole()->getAttributes())->toBe($webhook->fresh()?->getAttributes())
        ->and($delivery->fresh()?->status)->toBe(WebhookDeliveryStatus::Failed);
})->with(WEBHOOK_PAGE_ROUTES);

test('a member gets 403 for a webhook in the query, whether or not it exists', function (): void {
    $webhook = Webhook::factory()->create(['workspace_id' => actingInWebhookWorkspace(WorkspaceRole::Member)->id]);

    $this->get(WEBHOOK_PAGE.'?webhook='.$webhook->id)->assertForbidden();
    $this->get(WEBHOOK_PAGE.'?webhook='.Str::uuid())->assertForbidden();
});

test("another workspace's webhook is 404", function (): void {
    ownerActingIn();
    $webhook = Webhook::factory()->create();
    $delivery = WebhookDelivery::factory()->failed()->create(['webhook_id' => $webhook->id]);

    foreach (array_diff_key(WEBHOOK_PAGE_ROUTES, ['page' => true, 'store' => true]) as [$method, $path]) {
        callWebhookPageRoute($method, $path, $webhook->id, $delivery->id)->assertNotFound();
    }

    $this->get(WEBHOOK_PAGE.'?webhook='.$webhook->id)->assertNotFound();

    expect(Webhook::withoutGlobalScopes()->sole()->name)->toBe($webhook->name)
        ->and($delivery->fresh()?->status)->toBe(WebhookDeliveryStatus::Failed);
});

test("another webhook's delivery can't be read or resent", function (): void {
    [, $workspace] = ownerActingIn();
    $webhook = Webhook::factory()->create(['workspace_id' => $workspace->id]);
    $other = WebhookDelivery::factory()->failed()->create(['webhook_id' => Webhook::factory()->create(['workspace_id' => $workspace->id])->id]);

    $this->post(WEBHOOK_PAGE."/{$webhook->id}/deliveries/{$other->id}/resend")->assertNotFound();
    // Not an error: the log is pruned, so a delivery can be gone while the page is open.
    $this->get(WEBHOOK_PAGE."?webhook={$webhook->id}&delivery={$other->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('delivery', null));
});

test('create flashes the secret once', function (): void {
    [$user] = ownerActingIn();

    $response = $this->post(WEBHOOK_PAGE, webhookFormInput());

    $webhook = Webhook::query()->sole();
    // The new webhook's log opens, ready for a test.
    $response->assertRedirect(route('settings.workspace.webhooks', ['webhook' => $webhook->id]));
    expect($webhook->only(['name', 'url', 'events', 'created_by_user_id']))->toBe([...webhookFormInput(), 'created_by_user_id' => $user->id]);

    $shown = $this->get($response->headers->get('Location'));
    $shown->assertInertia(fn (AssertableInertia $page) => $page
        ->where('flash.webhookSecret', $webhook->secret)
        ->where('selectedWebhookId', $webhook->id));
    expect(substr_count(json_encode($shown->inertiaProps()), (string) json_encode($webhook->secret)))->toBe(1);

    $after = $this->get($response->headers->get('Location'));
    $after->assertInertia(fn (AssertableInertia $page) => $page->where('flash.webhookSecret', null));
    expect($after->getContent())->not->toContain('whsec_');
});

test('rotate flashes the new secret once and keeps the old one for a day', function (): void {
    [, $workspace] = ownerActingIn();
    $webhook = Webhook::factory()->create(['workspace_id' => $workspace->id]);
    $old = $webhook->secret;
    $page = WEBHOOK_PAGE.'?webhook='.$webhook->id;

    $this->from($page)->post(WEBHOOK_PAGE."/{$webhook->id}/rotate-secret")->assertRedirect($page);

    $webhook->refresh();
    expect($webhook->secret)->not->toBe($old)
        ->and($webhook->signingSecrets())->toBe([$webhook->secret, $old]);

    $shown = $this->get($page);
    $shown->assertInertia(fn (AssertableInertia $page) => $page->where('flash.webhookSecret', $webhook->secret));
    expect($shown->getContent())->not->toContain(trim((string) json_encode($old), '"'));

    $this->get($page)->assertInertia(fn (AssertableInertia $page) => $page->where('flash.webhookSecret', null));
});

test('validation errors come back to the form', function (array $input, array $errors): void {
    ownerActingIn();

    $this->from(WEBHOOK_PAGE)->post(WEBHOOK_PAGE, webhookFormInput($input))
        ->assertRedirect(WEBHOOK_PAGE)
        ->assertSessionHasErrors($errors)
        ->assertSessionMissing('flash.webhookSecret');

    expect(Webhook::query()->count())->toBe(0);
})->with([
    'private URL' => [['url' => 'https://internal.example.com/in'], ['url']],
    'plain http' => [['url' => 'http://hooks.example.com/in'], ['url' => 'Webhook URLs must use https.']],
    'no events' => [['events' => []], ['events']],
    'unknown event' => [['events' => ['post.exploded']], ['events.0']],
    'no name' => [['name' => ''], ['name']],
]);

test('a full workspace gets an error on the form', function (): void {
    [, $workspace] = ownerActingIn();
    Webhook::factory()->count(10)->create(['workspace_id' => $workspace->id]);

    $this->post(WEBHOOK_PAGE, webhookFormInput())
        ->assertSessionHasErrors(['name' => 'A workspace can have up to 10 webhooks.']);
});

test('edit changes the webhook, and the menu turns it off and on', function (): void {
    [, $workspace] = ownerActingIn();
    $webhook = Webhook::factory()->create(['workspace_id' => $workspace->id]);
    $path = WEBHOOK_PAGE.'/'.$webhook->id;

    $this->patch($path, webhookFormInput())->assertSessionHas('success', 'Webhook saved.');
    expect($webhook->refresh()->only(['name', 'url', 'events']))->toBe(webhookFormInput());

    $this->patch($path, ['enabled' => false])->assertSessionHas('success', 'Webhook turned off.');
    expect($webhook->refresh()->isEnabled())->toBeFalse();

    $this->patch($path, ['enabled' => true])->assertSessionHas('success', 'Webhook turned on.');
    expect($webhook->refresh()->isEnabled())->toBeTrue();

    $this->patch($path, ['url' => 'https://internal.example.com/in'])->assertSessionHasErrors('url');
    expect($webhook->refresh()->url)->toBe('https://hooks.example.com/in?key=1');
});

test('delete leaves the deleted webhook behind', function (): void {
    [, $workspace] = ownerActingIn();
    $webhook = Webhook::factory()->create(['workspace_id' => $workspace->id]);

    // Going back would open the log of a webhook that no longer exists.
    $this->from(WEBHOOK_PAGE.'?webhook='.$webhook->id)->delete(WEBHOOK_PAGE.'/'.$webhook->id)
        ->assertRedirect(route('settings.workspace.webhooks'))
        ->assertSessionHas('success', 'Webhook deleted.');

    expect(Webhook::query()->count())->toBe(0);
});

test('events carry availability', function (): void {
    ownerActingIn();

    $comments = 'Not instant. New posts are checked about every 30 minutes, older ones less often.';
    $messages = 'Not instant. Checked every 15 to 30 minutes.';

    $events = fn (): array => array_column($this->get(WEBHOOK_PAGE)->inertiaProps('events'), null, 'value');

    expect(array_keys($events()))->toBe(array_map(fn (WebhookEvent $event): string => $event->value, WebhookEvent::subscribable()))
        ->and($events()['post.published'])->toBe(['value' => 'post.published', 'label' => 'Post published', 'available' => true, 'note' => null])
        ->and($events()['comment.received'])->toBe(['value' => 'comment.received', 'label' => 'Comment received', 'available' => true, 'note' => $comments])
        ->and($events()['message.received'])->toBe(['value' => 'message.received', 'label' => 'Message received', 'available' => true, 'note' => $messages]);

    app(InstanceSettings::class)->update(['engagement_enabled' => false]);

    expect($events()['comment.received'])->toMatchArray(['available' => false, 'note' => 'Comments are turned off on this server.'])
        ->and($events()['message.received'])->toMatchArray(['available' => true, 'note' => $messages]);

    app(InstanceSettings::class)->update(['engagement_enabled' => true, 'messages_enabled' => false]);

    expect($events()['comment.received'])->toMatchArray(['available' => true, 'note' => $comments])
        ->and($events()['message.received'])->toMatchArray(['available' => false, 'note' => 'Direct messages are turned off on this server.']);
});

test('a webhook keeps an event that was switched off since when it is edited', function (): void {
    [, $workspace] = ownerActingIn();
    $webhook = Webhook::factory()->create(['workspace_id' => $workspace->id, 'events' => ['comment.received']]);
    app(InstanceSettings::class)->update(['engagement_enabled' => false]);

    $this->patch(WEBHOOK_PAGE.'/'.$webhook->id, webhookFormInput(['events' => ['post.published', 'comment.received']]))
        ->assertSessionHasNoErrors();

    expect($webhook->refresh()->events)->toBe(['post.published', 'comment.received']);
});

test('deliveries load for the chosen webhook, filtered, without bodies; one delivery loads with its body', function (): void {
    [, $workspace] = ownerActingIn();
    $webhook = Webhook::factory()->create(['workspace_id' => $workspace->id]);
    $delivered = WebhookDelivery::factory()->delivered()->create(['webhook_id' => $webhook->id, 'created_at' => now()->subHour()]);
    $failed = WebhookDelivery::factory()->failed()->create([
        'webhook_id' => $webhook->id,
        'body' => '{"type":"post.failed","data":{"text":"<b>hi</b>"}}',
        'response_excerpt' => '<script>alert(1)</script>',
    ]);
    WebhookDelivery::factory()->create(['webhook_id' => Webhook::factory()->create(['workspace_id' => $workspace->id])->id]);

    $this->get(WEBHOOK_PAGE.'?webhook='.$webhook->id)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('selectedWebhookId', $webhook->id)
        ->has('deliveries.data', 2)
        ->where('deliveries.data.0.id', $failed->id)
        ->where('deliveries.data.1.id', $delivered->id)
        ->missing('deliveries.data.0.body')
        ->missing('deliveries.data.0.response_excerpt')
        ->where('deliveries.next_cursor', null)
        ->where('deliveries.has_more', false)
        ->where('delivery', null));

    $this->get(WEBHOOK_PAGE."?webhook={$webhook->id}&status=delivered&delivery={$failed->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->has('deliveries.data', 1)
        ->where('deliveries.data.0.id', $delivered->id)
        ->where('delivery.id', $failed->id)
        ->where('delivery.body', ['type' => 'post.failed', 'data' => ['text' => '<b>hi</b>']])
        ->where('delivery.response_excerpt', '<script>alert(1)</script>'));
});

test('a partial reload runs only the queries of the props it asks for', function (): void {
    [, $workspace] = ownerActingIn();
    $webhook = Webhook::factory()->create(['workspace_id' => $workspace->id]);
    $delivery = WebhookDelivery::factory()->failed()->create(['webhook_id' => $webhook->id]);

    $tables = [];
    $this->get(WEBHOOK_PAGE."?webhook={$webhook->id}&delivery={$delivery->id}")->assertInertia(function (AssertableInertia $page) use (&$tables, $delivery): void {
        DB::listen(function ($query) use (&$tables): void {
            if (str_contains(unquotedSql($query->sql), 'from webhook')) {
                $tables[] = unquotedSql($query->sql);
            }
        });

        $page->reloadOnly('delivery', fn (AssertableInertia $reload) => $reload
            ->where('delivery.id', $delivery->id)
            ->missing('deliveries')
            ->missing('webhooks')
            ->missing('events'));
    });

    // The chosen webhook, then the delivery.
    expect($tables)->toHaveCount(2)
        ->and($tables[0])->toContain('from webhooks')
        ->and($tables[1])->toContain('from webhook_deliveries');
});

test('a background refresh of a webhook that was deleted meanwhile closes its log', function (): void {
    [, $workspace] = ownerActingIn();
    $webhook = Webhook::factory()->create(['workspace_id' => $workspace->id]);
    WebhookDelivery::factory()->failed()->create(['webhook_id' => $webhook->id]);
    $url = WEBHOOK_PAGE.'?webhook='.$webhook->id;

    $this->get($url)->assertInertia(function (AssertableInertia $page) use ($webhook): void {
        $webhook->delete();

        // A 404 here would pop up over the page every minute.
        $page->reloadOnly(['webhooks', 'selectedWebhookId', 'deliveries', 'delivery'], fn (AssertableInertia $reload) => $reload
            ->where('selectedWebhookId', null)
            ->where('webhooks', [])
            ->where('deliveries', null)
            ->where('delivery', null));
    });

    $this->get($url)->assertNotFound();
});

test('rotating or editing from the log of a webhook that was deleted meanwhile opens the other one', function (): void {
    [, $workspace] = ownerActingIn();
    $deleted = Webhook::factory()->create(['workspace_id' => $workspace->id]);
    $webhook = Webhook::factory()->create(['workspace_id' => $workspace->id]);
    $openLog = WEBHOOK_PAGE.'?webhook='.$deleted->id;
    $log = route('settings.workspace.webhooks', ['webhook' => $webhook->id]);
    $deleted->delete();

    // Going back would be a 404, and the flashed secret would be lost with it.
    $this->from($openLog)->post(WEBHOOK_PAGE."/{$webhook->id}/rotate-secret")->assertRedirect($log);
    $this->get($log)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('selectedWebhookId', $webhook->id)
        ->where('flash.webhookSecret', $webhook->refresh()->secret));

    $this->from($openLog)->patch(WEBHOOK_PAGE.'/'.$webhook->id, ['name' => 'Renamed'])->assertRedirect($log);
    $this->get($log)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('webhooks.0.name', 'Renamed'));
});

test('a background refresh that gets in before the redirect delivers the secret', function (): void {
    [, $workspace] = ownerActingIn();
    $webhook = Webhook::factory()->create(['workspace_id' => $workspace->id]);

    $this->get(WEBHOOK_PAGE)->assertInertia(function (AssertableInertia $page) use ($webhook): void {
        test()->post(WEBHOOK_PAGE."/{$webhook->id}/rotate-secret");

        // The app-wide refresh doesn't ask for `flash`, and whoever asks first uses it up.
        $page->reloadOnly('notifications', fn (AssertableInertia $reload) => $reload
            ->where('flash.webhookSecret', $webhook->refresh()->secret)
            ->where('flash.success', 'Secret rotated. Copy the new one now.')
            ->missing('webhooks'));
    });

    $this->get(WEBHOOK_PAGE)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('flash.webhookSecret', null)
        ->where('flash.success', null));
});

test('listing takes the same queries for any number of webhooks', function (): void {
    [, $workspace] = ownerActingIn();

    expectSteadyWebhookQueries($workspace, fn (): TestResponse => $this->get(WEBHOOK_PAGE)->assertOk());
});

test('a bad cursor keeps the filter, and a bad filter keeps the cursor', function (): void {
    [, $workspace] = ownerActingIn();
    $webhook = Webhook::factory()->create(['workspace_id' => $workspace->id]);
    $failed = WebhookDelivery::factory()->failed()->create(['webhook_id' => $webhook->id]);
    $deliveries = WebhookDelivery::factory()->delivered()->count(25)->sequence(
        fn ($sequence): array => ['created_at' => now()->subHours($sequence->index + 1)],
    )->create(['webhook_id' => $webhook->id]);
    $ids = fn (array $query): array => array_column($this->get(WEBHOOK_PAGE.'?'.http_build_query(['webhook' => $webhook->id, ...$query]))->assertOk()->inertiaProps('deliveries.data'), 'id');

    expect($ids(['status' => 'failed', 'cursor' => 'nonsense']))->toBe([$failed->id])
        ->and($ids(['status' => 'failed', 'cursor' => ['nonsense']]))->toBe([$failed->id])
        ->and($ids(['status' => 'exploded', 'cursor' => $this->get(WEBHOOK_PAGE.'?webhook='.$webhook->id)->inertiaProps('deliveries.next_cursor')]))->toBe([$deliveries->last()->id]);
});

test('the cursor loads the next page', function (): void {
    [, $workspace] = ownerActingIn();
    $webhook = Webhook::factory()->create(['workspace_id' => $workspace->id]);
    $deliveries = WebhookDelivery::factory()->count(26)->sequence(
        fn ($sequence): array => ['created_at' => Carbon::parse('2026-12-01')->addMinutes($sequence->index)],
    )->create(['webhook_id' => $webhook->id]);

    $first = $this->get(WEBHOOK_PAGE.'?webhook='.$webhook->id)->inertiaProps('deliveries');
    expect($first['data'])->toHaveCount(25)->and($first['has_more'])->toBeTrue();

    $this->get(WEBHOOK_PAGE.'?'.http_build_query(['webhook' => $webhook->id, 'cursor' => $first['next_cursor']]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('deliveries.data', 1)
            ->where('deliveries.data.0.id', $deliveries->first()->id)
            ->where('deliveries.has_more', false));
});

test('a filter or cursor that makes no sense shows the first page', function (string $query): void {
    [, $workspace] = ownerActingIn();
    $webhook = Webhook::factory()->create(['workspace_id' => $workspace->id]);
    WebhookDelivery::factory()->failed()->create(['webhook_id' => $webhook->id]);

    // Not a validation error: that redirects back, which for a bookmarked link is here again.
    $this->get(WEBHOOK_PAGE."?webhook={$webhook->id}&{$query}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('deliveries.data', 1));
})->with(['status=exploded', 'status[]=failed', 'cursor=nonsense', 'cursor[]=nonsense', 'delivery[]=x', 'limit=0']);

test('a webhook query that is not an id opens no log', function (): void {
    ownerActingIn();

    $this->get(WEBHOOK_PAGE.'?webhook[]=x')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('selectedWebhookId', null)->where('deliveries', null));
    $this->get(WEBHOOK_PAGE.'?webhook=x')->assertNotFound();
});

test('test and resend redirect back with a message', function (): void {
    [, $workspace] = ownerActingIn();
    $webhook = Webhook::factory()->create(['workspace_id' => $workspace->id]);
    $delivery = WebhookDelivery::factory()->failed()->create(['webhook_id' => $webhook->id]);
    $log = route('settings.workspace.webhooks', ['webhook' => $webhook->id]);
    $test = WEBHOOK_PAGE."/{$webhook->id}/test";
    $resend = WEBHOOK_PAGE."/{$webhook->id}/deliveries/{$delivery->id}/resend";

    // A test leaves the filter and page behind, which could hide it.
    $this->from($log.'&status=delivered')->post($test)->assertRedirect($log)
        ->assertSessionHas('success', 'Test on its way. The result shows up in the log.');
    $this->from($log.'&status=failed')->post($resend)->assertRedirect($log.'&status=failed')
        ->assertSessionHas('success', 'Resending. The result shows up in the log.');

    expect(WebhookDelivery::query()->where('event', WebhookEvent::Test)->count())->toBe(1)
        ->and($delivery->refresh()->status)->toBe(WebhookDeliveryStatus::Pending);

    $this->post($test)->assertSessionMissing('success')->assertSessionHas('error', 'A test is already waiting to be sent.');
    $this->post($resend)->assertSessionMissing('success')->assertSessionHas('error', 'This delivery is already waiting to be sent.');

    $this->patch(WEBHOOK_PAGE.'/'.$webhook->id, ['enabled' => false]);

    $this->post($test)->assertSessionHas('error', 'This webhook is turned off. Turn it on first.');
    $this->post($resend)->assertSessionHas('error', 'This webhook is turned off. Turn it on first.');
});

test('a send the queue refused is an error', function (): void {
    [, $workspace] = ownerActingIn();
    $webhook = Webhook::factory()->create(['workspace_id' => $workspace->id]);
    $delivery = WebhookDelivery::factory()->failed()->create(['webhook_id' => $webhook->id]);
    Exceptions::fake();
    Queue::shouldReceive('connection')->twice()->andThrow(new RuntimeException('queue is down'));

    foreach (['test', "deliveries/{$delivery->id}/resend"] as $action) {
        $this->post(WEBHOOK_PAGE."/{$webhook->id}/{$action}")
            ->assertRedirect()
            ->assertSessionMissing('success')
            ->assertSessionHas('error', 'Could not be queued. Nothing was sent, so try again in a moment.');
    }
});
