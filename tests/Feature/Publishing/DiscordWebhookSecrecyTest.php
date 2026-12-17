<?php

declare(strict_types=1);

use App\Dto\Publishing\PublishContext;
use App\Enums\Platform;
use App\Models\ConnectedAccount;
use App\Models\PostTarget;
use App\Services\Metrics\Connectors\DiscordMetricsConnector;
use App\Services\Publishing\Connectors\DiscordPublishConnector;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Sentry\Laravel\Features\HttpClientIntegration;
use Sentry\SentrySdk;
use Sentry\Tracing\TransactionContext;

/*
 * A Discord account's credential is its webhook URL, and the token is a segment
 * of its path, which survives every redaction of a query string. Anyone who has
 * it can post into the channel.
 */

/**
 * A webhook URL with a token made up here, so that it is not in the source
 * lines Sentry sends along.
 *
 * @return array{0: string, 1: string}
 */
function discordWebhookWithSecretToken(): array
{
    $token = Str::random(68);

    return ["https://discord.com/api/webhooks/123456789/{$token}", $token];
}

/**
 * From now on every request fails to connect, with the message cURL and Guzzle
 * really write, path included.
 */
function failEveryDiscordConnection(): void
{
    Http::globalRequestMiddleware(fn ($request) => $request->withUri($request->getUri()->withScheme('http')->withHost('127.0.0.1')->withPort(1)));
}

/**
 * Every line logged from now on, with its context.
 *
 * @return ArrayObject<int, string>
 */
function discordLogLines(): ArrayObject
{
    $lines = new ArrayObject;
    Log::listen(function ($message) use ($lines): void {
        $lines->append($message->message.json_encode($message->context, JSON_UNESCAPED_SLASHES));
    });

    return $lines;
}

/**
 * @return ArrayObject<int, string>
 */
function collectSentryEventsWithDiscordCalls(): ArrayObject
{
    $events = collectSentryEvents();
    app(HttpClientIntegration::class)->boot();

    return $events;
}

test('a discord post that cannot connect keeps the webhook token out of the log, the excerpt and Sentry', function (): void {
    [$url, $token] = discordWebhookWithSecretToken();
    $events = collectSentryEventsWithDiscordCalls();
    $lines = discordLogLines();
    failEveryDiscordConnection();
    $context = new PublishContext(
        target: PostTarget::factory()->create(['platform' => Platform::Discord->value]),
        segments: ['hello'],
        media: [],
        account: ConnectedAccount::factory()->create(['platform' => Platform::Discord->value]),
        credentials: ['webhook_url' => $url],
    );

    $result = app(DiscordPublishConnector::class)->publish($context);
    report(new RuntimeException('a later fault'));

    expect($result->responseExcerpt)->toContain('cURL error')->toContain('/api/webhooks/123456789/')->not->toContain($token)
        ->and($result->errorMessage)->not->toContain($token)
        ->and(implode("\n", (array) $lines))->toContain('/api/webhooks/123456789/')->not->toContain($token)
        ->and($events)->toHaveCount(1)
        ->and($events[0])->toContain('a later fault')->toContain('webhooks\\/123456789')->not->toContain($token);
});

test('a discord delete that cannot connect throws without the webhook token', function (): void {
    [$url, $token] = discordWebhookWithSecretToken();
    $events = collectSentryEventsWithDiscordCalls();
    failEveryDiscordConnection();
    $target = PostTarget::factory()->create(['platform' => Platform::Discord->value, 'remote_id' => 'm1', 'remote_ids' => ['m1']]);

    try {
        app(DiscordPublishConnector::class)->delete($target, ['webhook_url' => $url]);
        $this->fail('The delete should not reach Discord.');
    } catch (ConnectionException $exception) {
        report($exception);
    }

    $text = '';
    for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
        $text .= $e->getMessage()."\n";
    }

    expect($text)->toContain('cURL error')->toContain('/api/webhooks/123456789/')->not->toContain($token)
        ->and((string) $exception)->not->toContain($token)
        ->and($events)->toHaveCount(1)
        ->and($events[0])->not->toContain($token);
});

test('discord metrics that cannot connect fail without the webhook token', function (): void {
    [$url, $token] = discordWebhookWithSecretToken();
    failEveryDiscordConnection();
    $target = PostTarget::factory()->create(['platform' => Platform::Discord->value, 'remote_id' => 'm1', 'remote_ids' => ['m1']]);

    $result = app(DiscordMetricsConnector::class)->fetchPost($target->account, $target, ['webhook_url' => $url]);

    expect((string) $result->message)->toContain('cURL error')->not->toContain($token);
});

test('a traced discord call reaches Sentry without the webhook token', function (): void {
    [$url, $token] = discordWebhookWithSecretToken();
    $events = collectSentryEventsWithDiscordCalls();
    Http::fake(['https://discord.com/*' => Http::response(['id' => 'm1'])]);
    $hub = SentrySdk::getCurrentHub();
    $hub->getClient()?->getOptions()->setTracesSampleRate(1.0);
    $transaction = $hub->startTransaction(TransactionContext::make()->setName('discord call')->setSampled(true));
    $hub->setSpan($transaction);

    Http::post($url.'?wait=true', ['content' => 'hello']);
    $transaction->finish();

    expect($events)->toHaveCount(1)
        ->and($events[0])->toContain('webhooks\\/123456789')->toContain('wait=true')
        ->not->toContain($token);
});
