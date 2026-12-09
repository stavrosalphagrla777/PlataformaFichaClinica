<?php

namespace App\Providers;



use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{

    /**
     * Register any application services.
     */

    public function register(): void
    {
        //
    }


    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('clinical-login', function (Request $request) {
            $raw = $request->input('login') ?? $request->input('email') ?? '';

            $identifier = is_string($raw)
                ? Str::lower(trim($raw))
                : '';

            if ($identifier === '' || strlen($identifier) > 1024) {
                $identifier = 'invalid-login-identifier';
            }

            $ip = (string) $request->ip();

            return [
                Limit::perMinute(60)->by(
                    'login-ip:'.hash('sha256', $ip)
                ),
                Limit::perMinute(5)->by(
                    'login-identifier-ip:'.hash(
                        'sha256',
                        $identifier.'|'.$ip
                    )
                ),
            ];
        });
    }
}

