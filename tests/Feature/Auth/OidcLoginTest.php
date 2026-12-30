<?php

use App\Enums\SocialProvider;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Socialite\Facades\Socialite;

beforeEach(function () {
    config()->set('kit.auth.socialite.enabled', true);
    config()->set('kit.auth.socialite.providers', ['oidc']);
    config()->set('services.oidc', [
        'name' => 'Authentik',
        'issuer' => 'https://id.test/application/o/shoutrrr/',
        'client_id' => 'client-id',
        'client_secret' => 'secret/+value',
        'redirect' => null,
    ]);
});

/**
 * Fake the provider's discovery, token and userinfo endpoints.
 *
 * @param  array<string, mixed>  $claims
 * @param  array<string, mixed>  $discovery
 */
function fakeOidcProvider(array $claims = [], array $discovery = []): void
{
    Http::preventStrayRequests();
    Http::fake([
        'https://id.test/application/o/shoutrrr/.well-known/openid-configuration' => Http::response(array_merge([
            'issuer' => 'https://id.test/application/o/shoutrrr/',
            'authorization_endpoint' => 'https://id.test/authorize',
            'token_endpoint' => 'https://id.test/token',
            'userinfo_endpoint' => 'https://id.test/userinfo',
            'token_endpoint_auth_methods_supported' => ['client_secret_post', 'client_secret_basic'],
        ], $discovery)),
        'https://id.test/token' => Http::response(['access_token' => 'the-access-token', 'token_type' => 'Bearer']),
        'https://id.test/userinfo' => Http::response(array_merge([
            'sub' => 'subject-1',
            'name' => 'Ada Lovelace',
            'preferred_username' => 'ada',
            'email' => 'ada@example.com',
            'email_verified' => true,
        ], $claims)),
    ]);
}

/**
 * Start the flow and return the query the provider would receive.
 *
 * @return array<string, string>
 */
function startOidcLogin(): array
{
    $location = test()->get('/auth/oidc/redirect')->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);

    // Both test requests share one app, and a cached driver keeps the first request.
    Socialite::forgetDrivers();

    return $query;
}

test('the login page labels the button with the configured name', function () {
    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
        ->where('providers', [['provider' => 'oidc', 'label' => 'Authentik']]));

    expect(SocialProvider::Oidc->socialiteDriver())->toBe('oidc');
});

test('redirect uses the discovered endpoint with state and pkce', function () {
    fakeOidcProvider();

    $location = $this->get('/auth/oidc/redirect')->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith('https://id.test/authorize?')
        ->and($query)->toMatchArray([
            'client_id' => 'client-id',
            'redirect_uri' => route('auth.socialite.callback', 'oidc'),
            'scope' => 'openid profile email',
            'response_type' => 'code',
            'code_challenge_method' => 'S256',
        ])
        ->and($query['state'])->not->toBeEmpty()
        ->and($query['code_challenge'])->not->toBeEmpty();
});

test('redirect keeps a query string already on the authorization endpoint', function () {
    fakeOidcProvider(discovery: ['authorization_endpoint' => 'https://id.test/authorize?tenant=a']);

    expect($this->get('/auth/oidc/redirect')->headers->get('Location'))
        ->toStartWith('https://id.test/authorize?tenant=a&client_id=client-id&');
});

test('callback exchanges the code and registers a verified user', function () {
    fakeOidcProvider();
    $query = startOidcLogin();

    $this->get('/auth/oidc/callback?code=the-code&state='.$query['state'])->assertRedirect();

    $user = User::where('email', 'ada@example.com')->sole();
    $this->assertAuthenticatedAs($user);
    expect($user->name)->toBe('Ada Lovelace')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->socialAccounts()->sole()->only(['provider', 'provider_id', 'nickname']))
        ->toBe(['provider' => 'oidc', 'provider_id' => 'subject-1', 'nickname' => 'ada']);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://id.test/token'
        && $request['grant_type'] === 'authorization_code'
        && $request['code'] === 'the-code'
        && $request['client_secret'] === 'secret/+value'
        && mb_rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $query['code_challenge']);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://id.test/userinfo'
        && $request->hasHeader('Authorization', 'Bearer the-access-token'));
    // Discovery is cached across the two requests.
    Http::assertSentCount(3);
});

test('the client secret goes in the basic auth header unless the provider accepts it in the body', function (?array $methods) {
    fakeOidcProvider(discovery: ['token_endpoint_auth_methods_supported' => $methods]);
    $query = startOidcLogin();

    $this->get('/auth/oidc/callback?code=the-code&state='.$query['state']);

    $this->assertAuthenticated();
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://id.test/token'
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('client-id:secret%2F%2Bvalue'))
        && ! isset($request['client_secret']));
})->with([
    'basic only' => [['client_secret_basic']],
    'not advertised' => [null],
]);

test('an unverified or missing email_verified claim never takes over an existing account', function (mixed $verified) {
    $existing = User::factory()->create(['email' => 'ada@example.com']);
    fakeOidcProvider(['email_verified' => $verified]);
    $query = startOidcLogin();

    $this->get('/auth/oidc/callback?code=the-code&state='.$query['state'])
        ->assertRedirect(route('login'))
        ->assertSessionHas('error');

    $this->assertGuest();
    expect($existing->socialAccounts()->count())->toBe(0);
})->with([false, null, 'false']);

test('a signed-in user can connect the provider even when its email is unverified', function () {
    $user = User::factory()->create();
    fakeOidcProvider(['email_verified' => false]);
    $this->actingAs($user);
    $query = startOidcLogin();

    $this->get('/auth/oidc/callback?code=the-code&state='.$query['state'])
        ->assertRedirect(route('connections.edit'));

    expect($user->socialAccounts()->sole()->provider_id)->toBe('subject-1');
});

test('callback refuses a state it did not issue', function () {
    fakeOidcProvider();
    startOidcLogin();

    $this->get('/auth/oidc/callback?code=the-code&state=forged')
        ->assertRedirect(route('login'))
        ->assertSessionHas('error');

    $this->assertGuest();
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://id.test/token');
});

test('callback refuses a profile without a subject', function (mixed $subject) {
    fakeOidcProvider(['sub' => $subject]);
    $query = startOidcLogin();

    $this->get('/auth/oidc/callback?code=the-code&state='.$query['state'])
        ->assertRedirect(route('login'))
        ->assertSessionHas('error');

    $this->assertGuest();
    expect(User::count())->toBe(0);
})->with([null, '']);

test('redirect returns to login with an error when discovery cannot be used', function (array $discovery) {
    fakeOidcProvider(discovery: $discovery);

    $this->get('/auth/oidc/redirect')
        ->assertRedirect(route('login'))
        ->assertSessionHas('error', 'Unable to sign in with Authentik. Please try again.');
})->with([
    'another issuer' => [['issuer' => 'https://evil.test/']],
    'no authorization endpoint' => [['authorization_endpoint' => null]],
]);

test('redirect returns to login with an error when the issuer is unset or unreachable', function (?string $issuer) {
    config()->set('services.oidc.issuer', $issuer);
    Http::fake(['*' => Http::response(status: 503)]);

    $this->get('/auth/oidc/redirect')
        ->assertRedirect(route('login'))
        ->assertSessionHas('error');
})->with([null, 'https://id.test']);

test('a signed-in user returns to connections when discovery fails', function () {
    Http::fake(['*' => Http::response(status: 503)]);

    $this->actingAs(User::factory()->create())
        ->get('/auth/oidc/redirect')
        ->assertRedirect(route('connections.edit'))
        ->assertSessionHas('error');
});
