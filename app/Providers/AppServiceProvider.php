<?php

namespace App\Providers;

use App\Http\Controllers\OAuth\ApproveMcpAuthorizationController;
use App\Http\Controllers\OAuth\McpAuthorizationController;
use App\Models\McpApprovedApp;
use App\Support\ContentHost;
use App\Support\Credentials;
use App\Support\OAuthKeys;
use App\Support\TrustedProxies;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;
use Laravel\Passport\Passport;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GithubProvider;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The hosted MCP server registers only the OAuth routes it needs, in
        // routes/ai.php.
        Passport::ignoreRoutes();

        // A manual install never runs passport:keys: make the keys the first
        // time OAuth needs them
        $this->app->beforeResolving(AuthorizationServer::class, fn () => OAuthKeys::ensure());
        $this->app->beforeResolving(ResourceServer::class, fn () => OAuthKeys::ensure());

        // Passport gives its own authorization controller the web guard; ours extends it
        $this->app->when(McpAuthorizationController::class)->needs(StatefulGuard::class)
            ->give(fn () => Auth::guard(config('passport.guard', null)));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // framework.pub must never relay published files. With a content host but
        // no Worker signing key, production logs a critical error (at most every
        // ten minutes), /up fails, and the metric framework_content_worker_on is 0.
        $workerMissing = fn () => app()->isProduction() && ContentHost::enabled() && blank(config('framework.content_signing_key'));
        if ($workerMissing() && Cache::add('content-worker-missing-logged', true, 600)) {
            Log::critical('FW_CONTENT_SIGNING_KEY is missing: published files are being relayed through the app instead of the content Worker.');
        }
        Event::listen(DiagnosingHealth::class, function () use ($workerMissing) {
            if ($workerMissing()) {
                throw new RuntimeException('FW_CONTENT_SIGNING_KEY is missing; the content Worker is off.');
            }
        });

        // Signing in with GitHub uses its own OAuth app, which reads only email addresses
        Socialite::extend('github-login', fn () => Socialite::buildProvider(GithubProvider::class, config('services.github_login')));

        // An empty public/hot (left by a dev server that didn't finish
        // starting) would send every page to a dev server that isn't there.
        // Use the built assets instead.
        $hot = public_path('hot');
        if (is_file($hot) && filesize($hot) === 0) {
            Vite::useHotFile(storage_path('framework/vite.hot'));
        }

        // Fill in this server's credentials saved on the admin setup page,
        // wherever the environment leaves them unset
        Credentials::apply();

        // Proxies from config, so TRUSTED_PROXIES in .env works with a cached config too
        TrustProxies::at(TrustedProxies::resolve(config('framework.trusted_proxies')));

        $this->configurePassport();
    }

    /**
     * OAuth for the hosted MCP server: short access tokens, a month of
     * refresh, and our own consent screen with the access choice.
     */
    private function configurePassport(): void
    {
        Passport::tokensCan(['mcp:use' => 'Use Framework Cloud from an AI app']);
        Passport::tokensExpireIn(now()->addHour());
        Passport::refreshTokensExpireIn(now()->addDays(30));

        // Keys from PASSPORT_PRIVATE_KEY and PASSPORT_PUBLIC_KEY (Forge), or
        // storage/oauth-*.key files (OAuthKeys makes them when missing).
        Passport::authorizationView(function (array $parameters) {
            $redirectHost = McpApprovedApp::redirectHost((string) $parameters['request']->query('redirect_uri'), $parameters['client']);

            // A web app the person approved before connects again with the same access, without asking,
            // unless the app asks for the consent screen
            $prompt = explode(' ', (string) $parameters['request']->query('prompt'));
            $approved = in_array('consent', $prompt, true) ? null : McpApprovedApp::for($parameters['user']->id, $parameters['client']->name, $redirectHost);
            if ($approved !== null) {
                $request = $parameters['request'];
                $request->merge(['auth_token' => $parameters['authToken'], 'access' => $approved->access]);

                return app()->call([app(ApproveMcpAuthorizationController::class), '__invoke'], ['request' => $request]);
            }

            return Inertia::render('OAuth/Authorize', [
                'client' => ['name' => $parameters['client']->name],
                'user' => ['name' => $parameters['user']->name, 'email' => $parameters['user']->email],
                'authToken' => $parameters['authToken'],
                'csrfToken' => csrf_token(),
                'defaultAccess' => $parameters['user']->agent_access ?? 'full',
                'redirectHost' => $redirectHost,
                'redirectIsLocal' => McpApprovedApp::isLoopback($redirectHost),
            ]);
        });

        // One counter per IP across every embed route
        RateLimiter::for('embed', fn (Request $request) => Limit::perMinute(300)->by('embed:'.$request->ip()));

        RateLimiter::for('mcp-oauth', fn (Request $request) => Limit::perMinute(20)->by('mcp-oauth:'.$request->ip()));

        RateLimiter::for('mcp', function (Request $request) {
            $connection = $request->attributes->get('mcp_connection');

            return Limit::perMinute(120)->by($connection ? 'mcp:'.$connection->id : 'mcp-ip:'.$request->ip());
        });
    }
}
