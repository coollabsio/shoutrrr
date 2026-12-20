<?php

namespace App\Providers;

use App\Enums\Platform;
use App\Http\Controllers\Mcp\AuthorizationController as McpAuthorizationController;
use App\Models\PostMedia;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Auth\Socialite\ThreadsProvider;
use App\Services\Media\ImageCompressor;
use App\Services\Media\ImageToJpegConverter;
use App\Support\UuidKey;
use App\Support\ValueHidingDatabaseSessionHandler;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Inertia\ExceptionResponse;
use Inertia\Inertia;
use Laravel\Cashier\Cashier;
use Laravel\Passport\Http\Controllers\AuthorizationController as PassportAuthorizationController;
use Laravel\Passport\Passport;
use Laravel\Socialite\Facades\Socialite;
use Override;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    #[Override]
    public function register(): void
    {
        // Both classes take $maxPixels as a constructor default (a config() call can't be
        // a default expression), so the publish/convert pipeline needs this binding to
        // actually honor the configured decode guard rather than always falling back to
        // the compile-time constant.
        $this->app->when([ImageCompressor::class, ImageToJpegConverter::class])
            ->needs('$maxPixels')
            ->give(fn (): int => (int) config('media.max_image_pixels', ImageCompressor::DEFAULT_MAX_PIXELS));

        $this->app->bind(PassportAuthorizationController::class, McpAuthorizationController::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureErrorPages();
        $this->bindWorkspaceMedia();
        $this->configureTrustedProxies();
        $this->configureSignedUrls();
        $this->guardAgainstMisconfiguredStripe();
        $this->allowSlowMediaUploads();
        Cashier::useCustomerModel(Workspace::class);
        Cashier::calculateTaxes();

        // The database session driver, whose query faults would otherwise carry the
        // session, and with it a secret flashed for one-time display, into the logs.
        Session::extend('database', fn ($app) => new ValueHidingDatabaseSessionHandler(
            $app['db']->connection(config('session.connection')),
            (string) config('session.table'),
            (int) config('session.lifetime'),
            $app,
        ));

        // Threads has no first-party Socialite driver (separate OAuth surface
        // from the rest of Meta — authorizes at threads.net, token/API at
        // graph.threads.net). Hand-rolled to match the app's bespoke approach.
        Socialite::extend('threads', fn ($app) => Socialite::buildProvider(
            ThreadsProvider::class,
            config('services.threads'),
        ));

        // OAuth tokens issued for the MCP/API integration. Without explicit
        // lifetimes Passport defaults to ~1 year, so a leaked bearer is
        // effectively permanent.
        Passport::tokensExpireIn(now()->addHours(8));
        Passport::refreshTokensExpireIn(now()->addDays(30));

        // API keys (personal access tokens) are for long-lived automation. This is
        // just the default before ApiKeyManager::issue() overrides it per key with
        // the honest expiry (or ~100 years for a non-expiring key); every key is
        // also user-revocable from workspace settings.
        Passport::personalAccessTokensExpireIn(now()->addYears(100));

        Passport::tokensCan([
            'read' => 'Read workspace data',
            'write' => 'Create and modify workspace data',
        ]);

        RateLimiter::for('mcp', fn ($request) => Limit::perMinute(60)
            ->by($request->user()?->id ?: $request->ip()));

        RateLimiter::for('api', fn ($request) => Limit::perMinute(60)
            ->by($request->user()?->currentAccessToken()?->oauth_access_token_id ?: $request->ip()));

        // Per-platform throttle for outbound metrics-capture jobs so a large
        // account/post list can't trip the platforms' own rate limits.
        foreach (Platform::cases() as $platform) {
            RateLimiter::for("metrics-{$platform->value}", fn (): Limit => Limit::perMinute(30));
            RateLimiter::for("engagement-{$platform->value}", fn (): Limit => Limit::perMinute(10));
        }

        Gate::before(function (User $user, string $ability): ?bool {
            if (! str_starts_with($ability, 'workspace.')) {
                return null;
            }

            return $user->hasAllPermissions([$ability], Context::get('workspace_id'));
        });

        Passport::authorizationView(
            /** @param array<string, mixed> $parameters */
            function (array $parameters): Response {
                $user = request()->user();

                return response()->view('oauth.authorize', array_merge($parameters, [
                    'workspaces' => $user
                        ? $user->workspaceMemberships()->with('workspace')->get()
                            ->pluck('workspace')->filter()->values()
                        : collect(),
                ]));
            }
        );

    }

    private function allowSlowMediaUploads(): void
    {
        Http::globalMiddleware(fn (callable $handler): Closure => function (RequestInterface $request, array $options) use ($handler) {
            // A media upload on a slow line outlasts the 30 second default. Stays under PublishPostTarget's timeout.
            if (($request->getBody()->getSize() ?? PHP_INT_MAX) > 1_048_576) {
                $options['timeout'] = 600;
            }

            return $handler($request, $options);
        });
    }

    /**
     * Email service providers rewrite delivered links and append click-tracking
     * query parameters (utm_*, bento_uuid, …). Laravel signs the whole query
     * string, so those appended params would 403 the email-verification link.
     * Excluding them from signature validation keeps the id/hash path segments
     * and `expires` timestamp signed while ignoring the harmless tracking noise.
     */
    protected function configureSignedUrls(): void
    {
        /** @var array<int, string> $ignored */
        $ignored = config('auth.email_verification.ignored_signature_parameters', []);

        if ($ignored !== []) {
            ValidateSignature::except($ignored);
        }
    }

    /**
     * A cloud instance (SELF_HOSTED=false) sells subscriptions through Stripe, so
     * booting without the full Stripe configuration must fail fast. In particular,
     * a missing STRIPE_WEBHOOK_SECRET would make Cashier accept unsigned webhooks —
     * anyone could forge a subscription event and unlock the app for free.
     */
    protected function guardAgainstMisconfiguredStripe(): void
    {
        if (! (bool) config('subscriptions.enabled')) {
            return;
        }

        $required = [
            'cashier.key' => 'STRIPE_KEY',
            'cashier.secret' => 'STRIPE_SECRET',
            'cashier.webhook.secret' => 'STRIPE_WEBHOOK_SECRET',
        ];

        foreach ($required as $configKey => $envKey) {
            if ((string) config($configKey) === '') {
                throw new RuntimeException(
                    "Workspace subscriptions are enabled (SELF_HOSTED=false) but {$envKey} is not set. Refusing to boot."
                );
            }
        }
    }

    /**
     * Trust reverse-proxy forwarding headers (X-Forwarded-Proto/-Host/-Port) so
     * redirects, asset URLs, and OAuth redirect_uri values use the public HTTPS
     * scheme when the app is served behind a TLS-terminating proxy (Coolify/
     * Traefik). Off unless TRUSTED_PROXIES is configured. Set here rather than in
     * bootstrap/app.php because the config repository is not yet bound while the
     * middleware closure runs.
     */
    protected function configureTrustedProxies(): void
    {
        $trustedProxies = config('app.trusted_proxies');

        if (is_string($trustedProxies) && $trustedProxies !== '') {
            TrustProxies::at($trustedProxies);
        }
    }

    /**
     * Render HTTP errors through the Inertia UI instead of Laravel's default
     * HTML error templates.
     */
    protected function configureErrorPages(): void
    {
        Inertia::handleExceptionsUsing(function (ExceptionResponse $response): ?ExceptionResponse {
            if ($response->request->is('api/*') || $response->request->expectsJson()) {
                return null;
            }

            $status = $this->errorPageStatus($response);

            if (! in_array($status, [403, 404, 405, 419, 500, 503], true)) {
                return null;
            }

            $response->response->setStatusCode($status);

            return $response->render('error', [
                'status' => $status,
            ])->withSharedData();
        });
    }

    /**
     * Browsers probing a URL with GET should see "not found" instead of being
     * told which unsafe methods exist at that path.
     */
    protected function errorPageStatus(ExceptionResponse $response): int
    {
        if (
            $response->exception instanceof MethodNotAllowedHttpException
            && in_array($response->request->method(), ['GET', 'HEAD'], true)
        ) {
            return 404;
        }

        return $response->statusCode();
    }

    /**
     * `{media}` resolves the same way for posts, replies and conversations, so
     * it is bound once here rather than restated in each route file.
     *
     * Route-model binding runs before WorkspaceMiddleware sets the Context, so
     * the lookup scopes to the authed user's current workspace explicitly (a
     * foreign id 404s) instead of relying on PostMedia's global scope. UuidKey
     * keeps a malformed id from the query, which Postgres would refuse.
     */
    private function bindWorkspaceMedia(): void
    {
        Route::bind('media', fn (string $value): PostMedia => UuidKey::findOrFail(PostMedia::query()
            ->where('workspace_id', request()->user()?->current_workspace_id), $value));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        $this->guardAgainstProductionDebug();

        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * Refuse to boot a production app with debug mode on — it would expose full
     * stack traces and Ignition to the public.
     */
    public function guardAgainstProductionDebug(): void
    {
        if (app()->isProduction() && config('app.debug')) {
            throw new RuntimeException('APP_DEBUG must be false in production. Refusing to boot.');
        }
    }
}
