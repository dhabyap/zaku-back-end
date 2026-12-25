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
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        // Per session, because many mobile users share one carrier IP. The wider
        // per-IP cap stops someone from dodging the limit with made-up tokens.
        RateLimiter::for('api', function (Request $request) {
            $perMinute = (int) config('security.rate_limits.api', 120);
            $token = $request->bearerToken() ?? $request->cookie('token');

            return [
                Limit::perMinute($perMinute)->by('api|'.(is_string($token) && $token !== '' ? sha1($token) : $request->ip())),
                Limit::perMinute($perMinute * 5)->by('api-ip|'.$request->ip()),
            ];
        });

        RateLimiter::for('registration', fn (Request $request) => Limit::perMinute((int) config('security.rate_limits.registration', 5))->by($request->ip()));

        RateLimiter::for('login', fn (Request $request) => $this->perEmailAndIp($request, 'login', 5, 20));
        RateLimiter::for('verify-code', fn (Request $request) => $this->perEmailAndIp($request, 'verify-code', 5, 20));
        RateLimiter::for('verification', fn (Request $request) => $this->perEmailAndIp($request, 'verification', (int) config('security.rate_limits.verification', 3), 10));
        RateLimiter::for('password-reset', fn (Request $request) => $this->perEmailAndIp($request, 'password-reset', (int) config('security.rate_limits.password_reset', 3), 10));

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Limit guesses against one account from one address, and the total from one address.
     *
     * @return array<int, Limit>
     */
    private function perEmailAndIp(Request $request, string $name, int $perEmail, int $perIp): array
    {
        $email = $request->input('email');
        $email = is_string($email) ? strtolower(trim($email)) : '';

        return [
            Limit::perMinute($perEmail)->by($name.'|'.sha1($email).'|'.$request->ip()),
            Limit::perMinute($perIp)->by($name.'|'.$request->ip()),
        ];
    }
}
