<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware('api')
                ->group(base_path('routes/api.php'));

            // Intentionally omit the `api` group (which includes throttle:api at 60/min).
            // Qwik SSR issues many GETs from one IP; storefront uses its own limiter only.
            Route::prefix('api')
                ->middleware([
                    \App\Http\Middleware\FixAuthorizationHeader::class,
                    \Illuminate\Routing\Middleware\SubstituteBindings::class,
                    'storefront.business',
                    'storefront.content.locale',
                    'throttle:storefront',
                ])
                ->group(base_path('routes/storefront.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('api-login', function (Request $request) {
            $username = strtolower(trim((string) $request->input('username', '')));

            return Limit::perMinute(5)->by($request->ip().'|'.$username);
        });

        RateLimiter::for('kb-staff-login', function (Request $request) {
            $username = strtolower(trim((string) $request->input('username', '')));

            return Limit::perMinute(5)->by('kb-staff|'.$request->ip().'|'.$username);
        });

        RateLimiter::for('kb-api', function (Request $request) {
            return Limit::perMinute(60)->by('kb-api|'.($request->user()?->id ?: $request->ip()));
        });

        RateLimiter::for('pii-lookup', function (Request $request) {
            return Limit::perMinute(10)->by('pii|'.($request->user()?->id ?: $request->ip()));
        });

        RateLimiter::for('accounts-catalog', function (Request $request) {
            $perMinute = (int) config('services.accounts.catalog_rate_limit_per_minute', 300);

            return Limit::perMinute(max(1, $perMinute))->by('accounts-catalog|'.($request->user()?->id ?: $request->ip()));
        });

        RateLimiter::for('storefront', function (Request $request) {
            // Safe methods: shell loaders (settings/categories) + catalog reads from SSR.
            // Mutations (auth, checkout, contact) stay on the stricter write budget.
            $perMinute = $request->isMethodSafe()
                ? (int) config('storefront.rate_limit_read_per_minute', 600)
                : (int) config('storefront.rate_limit_per_minute', 120);

            return Limit::perMinute(max(1, $perMinute))->by($request->ip());
        });

        RateLimiter::for('storefront-auth', function (Request $request) {
            $perMinute = (int) config('storefront.auth_rate_limit_per_minute', 12);

            return Limit::perMinute(max(1, $perMinute))->by($request->ip());
        });

        // Email OTP issue endpoints (forgot + verify resend) — tighter than general auth.
        RateLimiter::for('storefront-otp', function (Request $request) {
            $perMinute = (int) config('storefront.otp_rate_limit_per_minute', 5);
            $email = strtolower(trim((string) $request->input('email', '')));

            return Limit::perMinute(max(1, $perMinute))->by($request->ip().'|'.$email);
        });

        // Staff web login email OTP issue (per IP + email)
        RateLimiter::for('auth-otp', function (Request $request) {
            $perMinute = max(1, (int) config('auth_otp.issue_per_minute', 5));
            $email = strtolower(trim((string) $request->input('email', '')));

            return Limit::perMinute($perMinute)->by($request->ip().'|'.$email);
        });

        // Staff login OTP verify guesses (per IP)
        RateLimiter::for('auth-otp-verify', function (Request $request) {
            return Limit::perMinute(12)->by($request->ip());
        });

        // Staff username/password login (per IP)
        RateLimiter::for('auth-password', function (Request $request) {
            return Limit::perMinute(12)->by($request->ip());
        });

        // Google Authenticator guesses during staff login (per IP)
        RateLimiter::for('auth-totp', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip());
        });

        RateLimiter::for('storefront-support-chat', function (Request $request) {
            $perMinute = (int) config('storefront.support_chat.rate_limit_per_minute', 30);

            return Limit::perMinute(max(1, $perMinute))->by($request->ip());
        });

        RateLimiter::for('storefront-pii-lookup', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip());
        });

        RateLimiter::for('storefront-checkout', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        RateLimiter::for('storefront-community-apply', function (Request $request) {
            return Limit::perMinute(20)->by($request->ip());
        });
    }
}
