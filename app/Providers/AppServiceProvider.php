<?php

namespace App\Providers;

use App\Console\GuardedQueueWorkCommand;
use App\Http\Middleware\ConfidentialAuthenticationThrottle;
use App\Http\Middleware\EnforceProductionCsrf;
use App\Services\ProductionSessionConfiguration;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Redirector;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Preserve Laravel's registered middleware identity and its route ordering.
        $this->app->bind(PreventRequestForgery::class, EnforceProductionCsrf::class);
        $this->app->bind(ThrottleRequests::class, ConfidentialAuthenticationThrottle::class);

        // Keep Laravel's native queue:work command and validate before processing.
        $this->app->extend(WorkCommand::class, static fn (WorkCommand $command, $app): GuardedQueueWorkCommand => new GuardedQueueWorkCommand($app['queue.worker'], $app['cache.store']));

        $session = $this->app->make(ProductionSessionConfiguration::class);

        if ($session->isProduction() && $session->violations() !== []) {
            // Laravel's response factory resolves the redirector, which normally
            // attaches the session store. Keep stateless responses available
            // without resolving an unsafe driver or changing its configuration.
            $this->app->singleton('redirect', fn ($app): Redirector => new Redirector($app['url']));
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Preserve Sanctum's checks and close the exact expiration boundary.
        Sanctum::authenticateAccessTokensUsing(
            static fn (PersonalAccessToken $token, bool $isValid): bool => $isValid
                && ($token->expires_at === null || $token->expires_at->isFuture())
        );

        // Register named limits when the framework actually resolves the
        // limiter. Configuration-only commands must not instantiate a cache
        // store or expose an invalid driver/connection during bootstrap.
        $this->callAfterResolving(RateLimiter::class, $this->registerAuthenticationRateLimiters(...));
    }

    private function registerAuthenticationRateLimiters(RateLimiter $limiter): void
    {
        $limiter->for('login', function (Request $request): array {
            $email = $request->input('email');

            $normalizedEmail = is_string($email)
                ? Str::lower(trim($email))
                : '';

            $ip = $request->ip() ?? 'unknown';

            $accountKey = hash('sha256', $normalizedEmail);

            return [
                Limit::perMinute(5)
                    ->by('login-ip:'.$ip),

                Limit::perMinutes(10, 10)
                    ->by('login-account-ip:'.$accountKey.':'.$ip),
            ];
        });

        $limiter->for('api-token', function (Request $request): array {
            $ip = $request->ip() ?? 'unknown';
            $limits = [
                Limit::perMinute(5)->by('api-token-ip:'.$ip),
            ];

            $email = $request->input('email');

            // Malformed identifiers still consume the IP quota.
            if (is_string($email) && trim($email) !== '' && Str::length($email) <= 255) {
                $accountKey = hash('sha256', Str::lower(trim($email)));

                $limits[] = Limit::perMinutes(10, 10)
                    ->by('api-token-account-ip:'.$accountKey.':'.$ip);
            }

            return $limits;
        });
    }
}
