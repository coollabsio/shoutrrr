<?php

use App\Dto\Publishing\PublishContext;
use App\Dto\Publishing\PublishResult;
use App\Enums\McpAccess;
use App\Enums\Platform;
use App\Enums\PostStatus;
use App\Enums\WorkspaceRole;
use App\Jobs\DeliverWebhook;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Models\McpGrantWorkspace;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\Api\ApiKeyManager;
use App\Services\Publishing\Contracts\PublishConnector;
use App\Services\Publishing\PublishConnectorRegistry;
use App\Support\DnsResolver;
use App\Support\PublicUrlGuard;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\Laravel\Http\SetRequestMiddleware;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Serializer\PayloadSerializer;
use Sentry\State\HubInterface;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Tests\TestCase;

ini_set('memory_limit', '512M');

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

/** What fakeDns(othersPublic: true) answers for a host missing from its table. */
const FAKE_PUBLIC_ADDRESS = '93.184.216.34';

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function (): void {
        DnsResolver::forget();
        fakeDns([], othersPublic: true);
    })
    ->afterEach(function (): void {
        wipeDatabaseAfterSchemaChange();
    })
    ->in('Feature', 'Unit');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', fn () => $this->toBe(1));

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * Issue a real key and return [User, Workspace, plaintextToken]. The user is a
 * member of the workspace.
 *
 * @return array{0: User, 1: Workspace, 2: string}
 */
function issuedKey(string $scope = 'write'): array
{
    if (! file_exists(storage_path('oauth-private.key'))) {
        Artisan::call('passport:keys', ['--no-interaction' => true]);
    }

    Client::factory()->asPersonalAccessTokenClient()->create(['provider' => 'users']);

    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $workspace->members()->create(['user_id' => $user->id, 'role' => 'admin']);

    [, $plain] = app(ApiKeyManager::class)->issue($workspace, $user, 'test', $scope, null);

    return [$user, $workspace, $plain];
}

/**
 * Replace DNS lookups with a fixed table: ['host' => ['ip', ...]]. Any host
 * missing from the table does not resolve, unless $othersPublic, when it
 * resolves to FAKE_PUBLIC_ADDRESS. Every test starts with
 * fakeDns([], othersPublic: true), so no test reaches real DNS.
 *
 * @param  array<string, list<string>>  $hosts
 */
function fakeDns(array $hosts, bool $othersPublic = false): void
{
    app()->instance(DnsResolver::class, new class($hosts, $othersPublic) extends DnsResolver
    {
        /** @param array<string, list<string>> $hosts */
        public function __construct(private readonly array $hosts, private readonly bool $othersPublic) {}

        public function lookup(string $host): array
        {
            return $this->hosts[$host] ?? ($this->othersPublic ? [FAKE_PUBLIC_ADDRESS] : []);
        }
    });
}

/**
 * Keep Bluesky account discovery off the network: handles do not resolve, so the
 * connector falls back to bsky.social, which resolves to a public address. Extra
 * hosts join the DNS table.
 *
 * @param  array<string, list<string>>  $hosts
 */
function fakeBlueskyDiscovery(array $hosts = []): void
{
    fakeDns(['bsky.social' => ['18.218.53.40'], ...$hosts], othersPublic: true);
    Http::fake(['*xrpc/com.atproto.identity.resolveHandle*' => Http::response([], 400)]);
}

/**
 * Let the media fetchers reach a local test server: `media.test` resolves to
 * $addresses and the guard treats every address as public, so only the
 * transport (pinning, proxies, redirects, size caps) is under test.
 *
 * @param  list<string>  $addresses
 */
function allowLoopbackMediaHost(array $addresses = ['127.0.0.1']): void
{
    fakeDns(['media.test' => $addresses]);

    app()->instance(PublicUrlGuard::class, new class(app(DnsResolver::class)) extends PublicUrlGuard
    {
        public function isPublic(string $ip): bool
        {
            return true;
        }
    });
}

/**
 * Run $callback with every proxy environment variable pointing at $proxyUrl,
 * then restore them.
 */
function withEnvironmentProxy(string $proxyUrl, Closure $callback): mixed
{
    $names = ['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'];
    $previous = array_combine($names, array_map(static fn (string $name): string|false => getenv($name), $names));

    try {
        foreach ($names as $name) {
            putenv("{$name}={$proxyUrl}");
        }

        return $callback();
    } finally {
        foreach ($previous as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }
}

/**
 * The most memory $callback allocates above what was in use before it ran,
 * whether it returns or throws.
 */
function peakMemoryDuring(Closure $callback): int
{
    $before = memory_get_usage();
    memory_reset_peak_usage();

    try {
        $callback();
    } catch (Throwable) {
        // The caller asserts on the outcome separately.
    }

    return memory_get_peak_usage() - $before;
}

/**
 * A temp file holding a gzip stream that inflates to $inflatedBytes of "a". The
 * caller deletes it.
 */
function gzipBombFile(int $inflatedBytes): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'gzbomb');
    $gz = gzopen($path, 'wb9');
    $chunk = str_repeat('a', 1024 * 1024);

    for ($written = 0; $written < $inflatedBytes; $written += strlen($chunk)) {
        gzwrite($gz, $chunk);
    }

    gzclose($gz);

    return $path;
}

/**
 * Start `php -S` on a free local port with the given router code (the body of a
 * PHP file, without the opening tag). The router can append to the file named
 * by getenv('ROUTER_LOG'). Call the returned `stop` closure in a `finally`.
 *
 * A free port can be taken by another process (a parallel test) before the
 * server binds it, so the server counts as started only once it says so, and
 * it is tried again on a fresh port when it can't bind. $firstPort is the port
 * of the first try.
 *
 * @return array{port: int, log: string, stop: Closure(): void, requests: Closure(): list<array<string, string>>}
 */
function startLocalHttpServer(string $router, ?int $firstPort = null): array
{
    $routerPath = tempnam(sys_get_temp_dir(), 'router');
    $log = tempnam(sys_get_temp_dir(), 'routerlog');
    $output = tempnam(sys_get_temp_dir(), 'routerout');
    file_put_contents($routerPath, '<?php '.$router);

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $port = $attempt === 1 && $firstPort !== null ? $firstPort : freeLocalPort();
        file_put_contents($output, '');

        $process = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $routerPath],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', $output, 'w']],
            $pipes,
            null,
            [...getenv(), 'ROUTER_LOG' => $log],
        );

        if (localHttpServerStarted($process, $output, $port)) {
            return [
                'port' => $port,
                'log' => $log,
                'stop' => function () use ($process, $routerPath, $log, $output): void {
                    proc_terminate($process);
                    proc_close($process);
                    @unlink($routerPath);
                    @unlink($log);
                    @unlink($output);
                },
                'requests' => fn (): array => array_map(
                    static fn (string $line): array => array_change_key_case(json_decode($line, true), CASE_LOWER),
                    array_values(array_filter(explode("\n", (string) file_get_contents($log)))),
                ),
            ];
        }

        proc_terminate($process);
        proc_close($process);
    }

    $reason = trim((string) file_get_contents($output));
    @unlink($routerPath);
    @unlink($log);
    @unlink($output);

    throw new RuntimeException("The local test server did not start: {$reason}");
}

/** A local port no one listens on right now. */
function freeLocalPort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string) stream_socket_get_name($socket, false);
    fclose($socket);

    return (int) substr($name, strrpos($name, ':') + 1);
}

/**
 * Wait until `php -S` says it listens on $port (true), exits because it can't
 * bind it (false), or 10 seconds pass (false).
 *
 * @param  resource  $process
 */
function localHttpServerStarted(mixed $process, string $output, int $port): bool
{
    $deadline = microtime(true) + 10;

    while (microtime(true) < $deadline) {
        if (str_contains((string) file_get_contents($output), "(http://127.0.0.1:{$port}) started")) {
            return true;
        }

        if (! proc_get_status($process)['running']) {
            return false;
        }

        usleep(10_000);
    }

    return false;
}

/**
 * Run a webhook job once the way a worker does, through its middleware, with
 * release(), delete() and fail() recorded on the job instead of a real queue.
 */
function runWebhookJob(DeliverWebhook $job): DeliverWebhook
{
    $job->withFakeQueueInteractions();

    (new Pipeline(app()))
        ->send($job)
        ->through($job->middleware())
        ->then(fn (DeliverWebhook $job): mixed => app()->call([$job, 'handle']));

    return $job;
}

/**
 * The decoded body of a webhook delivery.
 *
 * @return array<string, mixed>
 */
function webhookBody(WebhookDelivery $delivery): array
{
    return json_decode($delivery->body, true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Make the $nth row of $model stored from now on fail, once.
 *
 * @param  class-string<Model>  $model
 */
function failNthInsert(string $model, int $nth): void
{
    $inserts = 0;
    $model::creating(function () use (&$inserts, $nth): void {
        if (++$inserts === $nth) {
            throw new RuntimeException("insert {$nth} failed");
        }
    });
}

/**
 * Make every insert of $model whose $column holds $value fail, on every run, the way
 * Postgres and MySQL refuse a value that does not fit its column (SQLSTATE 22001).
 * SQLite enforces no column lengths, so the suite cannot provoke it for real.
 *
 * @param  class-string<Model>  $model
 */
function failInsertsWithDataError(string $model, string $column, string $value): void
{
    $model::creating(function (Model $row) use ($column, $value): void {
        if ($row->getAttribute($column) === $value) {
            $driverError = new PDOException('SQLSTATE[22001]: String data, right truncated');
            $driverError->errorInfo = ['22001', 1406, 'Data too long'];

            throw new QueryException('testing', 'insert', [], $driverError);
        }
    });
}

/**
 * Act as a second worker: store $row right after the code under test has looked
 * for it in $table and found nothing.
 */
function storeAfterLookup(string $table, Model $row): void
{
    DB::listen(function (QueryExecuted $query) use ($table, $row): void {
        if (! $row->exists && str_starts_with(unquotedSql($query->sql), "select * from {$table} ")) {
            $row->save();
        }
    });
}

/**
 * SQL without the quotes around its names, so a test can match it on any
 * database: MySQL quotes names with backticks, SQLite and Postgres with double quotes.
 */
function unquotedSql(string $sql): string
{
    return str_replace(['"', '`'], '', $sql);
}

/**
 * The SQL of every query from now on that binds exactly $value. Postgres refuses
 * a malformed id compared with a uuid column, where SQLite just finds nothing, so
 * such an id must never get this far.
 *
 * @return ArrayObject<int, string>
 */
function queriesBinding(string $value): ArrayObject
{
    $queries = new ArrayObject;

    // Seen before the query runs, so a refused one is listed too.
    DB::beforeExecuting(function (string $sql, array $bindings) use ($value, $queries): void {
        if (in_array($value, $bindings, true)) {
            $queries->append($sql);
        }
    });

    return $queries;
}

/**
 * Build a 4x4 transparent PNG as raw bytes for media-conversion tests.
 */
function transparentPng(int $width = 4, int $height = 4): string
{
    $image = imagecreatetruecolor($width, $height);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/**
 * Create a pending X PostTarget (with account + secret) ready to publish.
 *
 * @param  array<int, string>  $segments
 */
function publishTarget(array $segments = ['hello'], string $status = 'pending'): PostTarget
{
    $post = Post::factory()->create(['status' => PostStatus::Publishing]);
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::X->value,
        'token_expires_at' => now()->addHour(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'tok',
    ]);

    return PostTarget::factory()->for($post)->create([
        'connected_account_id' => $account->id,
        'platform' => Platform::X->value,
        'sections' => $segments,
        'status' => $status,
    ]);
}

/**
 * Swap the publish connector registry for a stub returning the given result
 * (or invoking the given callable with the PublishContext).
 */
function bindConnector(PublishResult|callable $result): void
{
    $connector = new class($result) implements PublishConnector
    {
        public function __construct(private $result) {}

        public function publish(PublishContext $context): PublishResult
        {
            return is_callable($this->result) ? ($this->result)($context) : $this->result;
        }

        public function delete(PostTarget $target, array $credentials): void {}
    };

    app()->instance(PublishConnectorRegistry::class, new class($connector) extends PublishConnectorRegistry
    {
        public function __construct(private PublishConnector $connector) {}

        public function for(Platform $platform): PublishConnector
        {
            return $this->connector;
        }
    });
}

/**
 * Create a Passport access token bound to the given workspace and install it
 * on the user so that WorkspaceTool::workspaceId() can resolve it via token().
 *
 * We create the Token model directly (bypassing the OAuth flow) because the
 * full personal-access grant requires a running authorization server. We then
 * wrap it in an AccessToken (the ScopeAuthorizable that withAccessToken expects),
 * with 'oauth_access_token_id' set so AccessToken::__get('id') proxies to the
 * underlying Token id, which is what WorkspaceTool::workspaceId() reads.
 */
function bindTokenToWorkspace(User $user, Workspace $workspace, McpAccess $access = McpAccess::Full): McpGrantWorkspace
{
    // A real MCP grant is only ever issued for a workspace the user belongs to
    // (CaptureMcpWorkspaceSelection verifies membership at consent), so model that.
    WorkspaceMembership::query()->firstOrCreate(
        ['workspace_id' => $workspace->id, 'user_id' => $user->id],
        ['role' => WorkspaceRole::Member],
    );

    $client = Client::factory()->asPersonalAccessTokenClient()->create([
        'provider' => 'users',
        'secret' => Str::random(40),
    ]);

    $tokenId = Str::random(80);

    $token = Passport::token()->forceFill([
        'id' => $tokenId,
        'user_id' => $user->id,
        'client_id' => $client->id,
        'name' => 'mcp-test',
        'scopes' => [],
        'revoked' => false,
        'expires_at' => now()->addYear(),
    ]);
    $token->save();

    $grant = McpGrantWorkspace::create([
        'user_id' => $user->id,
        'client_id' => $client->id,
        'workspace_id' => $workspace->id,
        'access_token_id' => $tokenId,
        'access' => $access,
    ]);

    // AccessToken wraps the underlying Token and implements ScopeAuthorizable.
    // Setting oauth_access_token_id allows AccessToken::__get('id') to proxy
    // to the Token model's primary key, which is what WorkspaceTool::workspaceId()
    // reads via $request->user()->token()->id.
    $accessToken = new AccessToken(['oauth_access_token_id' => $tokenId]);

    // actingAs() stores the same $user instance on the guard, so token() remains
    // set when the tool resolves $request->user() from the auth guard.
    $user->withAccessToken($accessToken);

    return $grant;
}

/**
 * A real bearer JWT whose token id is the grant's access token, so HTTP calls to
 * /mcp authenticate through the api guard (and honour revocation).
 */
function mcpBearerForGrant(McpGrantWorkspace $grant): string
{
    $result = User::query()->findOrFail($grant->user_id)->createToken('mcp-http-test');

    Passport::token()->newQuery()->whereKey($grant->access_token_id)->delete();
    $grant->forceFill(['access_token_id' => $result->token->id])->save();

    return $result->accessToken;
}

/**
 * Create a workspace owned by a fresh user and act as them. Shared across the
 * connected-accounts Feature suite (ConnectOAuthTest, ConnectLinkedInPagesTest,
 * ...) — kept here rather than duplicated per-file to avoid "cannot redeclare
 * function" fatals when multiple test files load in the same process.
 *
 * @return array{0: User, 1: Workspace}
 */
function ownerActingIn(): array
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['owner_id' => $user->id]);
    WorkspaceMembership::factory()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'role' => WorkspaceRole::Owner,
    ]);
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    test()->actingAs($user);

    return [$user, $workspace];
}

/**
 * Fake a Socialite driver's OAuth user for a connected-accounts callback test.
 * Shared across the connected-accounts Feature suite — see ownerActingIn().
 *
 * @param  array<string, mixed>  $data
 */
function fakeOAuthUser(string $driver, array $data): SocialiteUser
{
    $user = (new SocialiteUser)
        ->map([
            'id' => $data['id'],
            'nickname' => $data['nickname'] ?? null,
            'name' => $data['name'] ?? null,
            'avatar' => $data['avatar'] ?? null,
        ])
        ->setToken($data['token'] ?? 'tok');

    if (array_key_exists('refreshToken', $data) && $data['refreshToken'] !== null) {
        $user->setRefreshToken($data['refreshToken']);
    }

    if (array_key_exists('expiresIn', $data) && $data['expiresIn'] !== null) {
        $user->setExpiresIn($data['expiresIn']);
    }

    if (array_key_exists('approvedScopes', $data)) {
        $user->setApprovedScopes($data['approvedScopes']);
    }

    $provider = Mockery::mock(AbstractProvider::class);
    $provider->shouldReceive('setScopes')->andReturnSelf();
    $provider->shouldReceive('redirectUrl')->andReturnSelf();
    $provider->shouldReceive('redirect')->andReturn(redirect('https://provider.test/oauth'));
    $provider->shouldReceive('user')->andReturn($user);

    Socialite::shouldReceive('driver')->with($driver)->andReturn($provider);

    return $user;
}

/**
 * Give a post one publishable X target (an account in the post's workspace with
 * plain text), so schedule/queue/publish readiness checks pass.
 */
function addPublishableTarget(Post $post, string $text = 'hello'): PostTarget
{
    $account = ConnectedAccount::factory()->create([
        'workspace_id' => $post->workspace_id,
        'platform' => Platform::X->value,
    ]);

    return PostTarget::factory()->for($post)->create([
        'connected_account_id' => $account->id,
        'platform' => Platform::X->value,
        'sections' => [$text],
    ]);
}

/**
 * Turn subscriptions on and make the workspace a non-initial, unsubscribed one,
 * so WorkspaceSubscriptionGate::canPublish() returns false for it.
 */
function withoutSubscription(Workspace $workspace): void
{
    config(['subscriptions.enabled' => true]);
    $workspace->forceFill(['is_initial' => false])->save();
}

/**
 * The structuredContent of an MCP tool test response, as a plain array.
 *
 * @return array<string, mixed>
 */
function structuredContentOf(TestResponse $response): array
{
    $content = [];
    $response->assertStructuredContent(function (AssertableJson $json) use (&$content): void {
        $content = $json->toArray();
        $json->etc();
    });

    return $content;
}

/**
 * Assert a value fits a JSON Schema fragment as the MCP tools emit them: type
 * (string or list, with "null"), object properties and array items. Enough to
 * catch a tool returning what its outputSchema says it never does, which strict
 * clients reject.
 *
 * @param  array<string, mixed>  $schema
 */
function expectMatchesSchema(array $schema, mixed $value, string $path = '$'): void
{
    $types = (array) ($schema['type'] ?? []);
    $actual = match (true) {
        $value === null => 'null',
        is_bool($value) => 'boolean',
        is_int($value) => 'integer',
        is_float($value) => 'number',
        is_string($value) => 'string',
        is_array($value) && array_is_list($value) && $value !== [] => 'array',
        is_array($value) => 'object',
        default => get_debug_type($value),
    };
    $accepted = $types === []
        || in_array($actual, $types, true)
        || ($actual === 'integer' && in_array('number', $types, true))
        || ($value === [] && (in_array('array', $types, true) || in_array('object', $types, true)));

    expect($accepted)->toBeTrue("{$path} is {$actual}, schema allows ".implode('|', $types));

    if ($actual === 'object' && isset($schema['properties']) && is_array($value)) {
        foreach ($schema['properties'] as $key => $property) {
            if (array_key_exists($key, $value)) {
                expectMatchesSchema($property, $value[$key], "{$path}.{$key}");
            }
        }
        foreach ($schema['required'] ?? [] as $key) {
            expect(array_key_exists($key, $value))->toBeTrue("{$path}.{$key} is required");
        }
    }

    if ($actual === 'array' && isset($schema['items']) && is_array($value)) {
        foreach ($value as $index => $item) {
            expectMatchesSchema($schema['items'], $item, "{$path}[{$index}]");
        }
    }
}

/**
 * Add webhooks one after another, each by someone else, and check that listing
 * them never takes more queries. The clock stands still meanwhile: an API key
 * records when it was last used only when that second changes, so calls that
 * straddle a second would differ by that one write.
 *
 * @param  Closure(): mixed  $list
 */
function expectSteadyWebhookQueries(Workspace $workspace, Closure $list): void
{
    test()->freezeSecond();
    $count = function () use ($list): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $list();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $add = fn () => Webhook::factory()->for($workspace)->create([
        'created_by_user_id' => WorkspaceMembership::factory()->create(['workspace_id' => $workspace->id])->user_id,
    ]);

    $add();
    // The first call also fills caches.
    $list();
    $one = $count();
    $add();
    $add();

    expect($one)->toBeGreaterThan(0)->and($count())->toBe($one);
}

/**
 * Send what is reported from now on to a list instead of Sentry, through the
 * app's own Sentry settings.
 *
 * @return ArrayObject<int, string> each event as it would leave this server
 */
function collectSentryEvents(): ArrayObject
{
    /** @var ArrayObject<int, string> $events */
    $events = new ArrayObject;
    config(['sentry.dsn' => 'https://public@o1.ingest.sentry.io/1', 'sentry.traces_sample_rate' => null]);

    app()->extend(ClientBuilder::class, fn (ClientBuilder $builder): ClientBuilder => $builder->setTransport(new class($events, $builder->getOptions()) implements TransportInterface
    {
        /** @param ArrayObject<int, string> $events */
        public function __construct(private readonly ArrayObject $events, private readonly Options $options) {}

        public function send(Event $event): Result
        {
            $this->events->append((new PayloadSerializer($this->options))->serialize($event));

            return new Result(ResultStatus::success(), $event);
        }

        public function close(?int $timeout = null): Result
        {
            return new Result(ResultStatus::success());
        }
    }));
    // Pushed at boot only when Sentry is set up.
    app(Kernel::class)->pushMiddleware(SetRequestMiddleware::class);
    app()->forgetInstance(HubInterface::class);
    SentrySdk::setCurrentHub(app(HubInterface::class));

    return $events;
}

/**
 * MySQL commits the open transaction before every schema change, which ends the
 * one each test runs in, and the savepoints of the transactions the code under
 * test is in. Open them again, so the rest of the test is still rolled back.
 * What was written before the change is kept, so it is wiped after the test.
 * Other databases change their schema inside the transaction.
 */
function resumeTestTransactionAfterSchemaChange(): void
{
    if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        return;
    }

    app()->instance('tests.schema-changed', true);
    $pdo = DB::getPdo();

    if ($pdo->inTransaction()) {
        return;
    }

    $pdo->beginTransaction();

    for ($level = 2; $level <= DB::transactionLevel(); $level++) {
        $pdo->exec("savepoint trans{$level}");
    }
}

/**
 * On MySQL, where a schema change outlives the test, put the schema back with
 * $restore after the test, whether it passed or not. Call it before the change.
 *
 * @param  Closure(): void  $restore
 */
function restoreSchemaAfterTest(Closure $restore): void
{
    if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        return;
    }

    app()->instance('tests.schema-changed', true);
    app()->instance('tests.schema-restores', [...(app()->bound('tests.schema-restores') ? app('tests.schema-restores') : []), $restore]);
}

/**
 * Leave the database as a fresh migration does after a test that changed its
 * schema on MySQL, then open the transaction RefreshDatabase rolls back, which
 * would otherwise migrate afresh for the next test, a far slower way.
 */
function wipeDatabaseAfterSchemaChange(): void
{
    if (! app()->bound('tests.schema-changed')) {
        return;
    }

    $pdo = DB::getPdo();

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    foreach (app()->bound('tests.schema-restores') ? app('tests.schema-restores') : [] as $restore) {
        $restore();
    }

    if (DB::getDriverName() === 'pgsql') {
        foreach (DB::select("select tgrelid::regclass::text as name from pg_trigger where tgname = 'forced_fault'") as $trigger) {
            DB::unprepared("drop trigger forced_fault on {$trigger->name}");
        }

        $tables = array_diff(Schema::getTableListing(schemaQualified: false), ['migrations']);
        DB::unprepared('truncate table '.implode(', ', array_map(DB::getQueryGrammar()->wrapTable(...), $tables)).' restart identity cascade');
        $pdo->beginTransaction();

        return;
    }

    DB::unprepared('drop trigger if exists forced_fault');
    Schema::withoutForeignKeyConstraints(function (): void {
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if ($table !== 'migrations') {
                DB::table($table)->delete();
            }
        }
    });
    $pdo->beginTransaction();
}

/**
 * On Postgres a fault aborts the whole transaction it happens in, so a test that
 * forces one and then reads the database can't run in the transaction
 * RefreshDatabase rolls back. Leave it: the rest of the test commits as the app
 * does in production, and the database is wiped after the test. Call it before
 * the test writes anything. Other databases recover from the fault in place.
 */
function leaveTestTransactionOnPostgres(): void
{
    if (DB::getDriverName() !== 'pgsql') {
        return;
    }

    DB::rollBack(0);
    app()->instance('tests.schema-changed', true);
}

/**
 * Make the database refuse every $operation ('insert' or 'update') of a table from
 * now on, with a constraint fault whose message quotes the row, as Postgres does.
 * Postgres quotes the real row; SQLite and MySQL, which can't, quote $quoted.
 */
function refuseWebhookWrites(string $table, string $operation, string $quoted): void
{
    if (DB::getDriverName() === 'pgsql') {
        DB::unprepared(<<<'SQL'
            create or replace function forced_fault() returns trigger language plpgsql as $$
            begin
                raise exception using
                    errcode = '23514',
                    message = format('new row for relation "%s" violates check constraint "forced_fault"', tg_table_name),
                    detail = format('Failing row contains %s.', new);
            end
            $$
            SQL);
        DB::unprepared("create trigger forced_fault before {$operation} on {$table} for each row execute function forced_fault()");

        return;
    }

    if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        DB::unprepared("create trigger forced_fault before {$operation} on {$table} for each row signal sqlstate '23000' set message_text = 'Failing row contains ({$quoted}).'");
        resumeTestTransactionAfterSchemaChange();

        return;
    }

    DB::unprepared("create trigger forced_fault before {$operation} on {$table} begin select raise(abort, 'Failing row contains ({$quoted}).'); end");
}

/** Everything a log, Sentry or the failed_jobs table could take from an exception. */
function renderWebhookFault(Throwable $fault): string
{
    $text = (string) $fault;

    for ($e = $fault; $e !== null; $e = $e->getPrevious()) {
        $text .= "\n".$e->getMessage().json_encode([
            $e instanceof PDOException ? $e->errorInfo : null,
            $e instanceof QueryException ? [$e->getSql(), $e->getRawSql(), $e->getBindings()] : null,
        ], JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    return $text;
}
