<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\HttpFoundation\Response;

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
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        $rateLimitJson = static function (string $label, string $message): \Closure {
            return static function (Request $request, array $headers) use ($label, $message): Response {
                $retryAfter = (int) ($headers['Retry-After'] ?? 15);

                return response()->json([
                    'accepted' => false,
                    'code' => 'RATE_LIMITED',
                    'message' => "{$message} Coba lagi dalam {$retryAfter} detik.",
                    'trace' => [
                        [
                            'step' => 'IP_RATE_LIMIT_429',
                            'status' => 'FAIL',
                            'detail' => "{$label} dibatasi untuk IP {$request->ip()} — tunggu {$retryAfter} detik.",
                        ],
                    ],
                ], 429, $headers);
            };
        };

        RateLimiter::for('attendance-write', function (Request $request) use ($rateLimitJson): Limit {
            return Limit::perMinute(30)
                ->by('attendance:write:'.(string) $request->ip())
                ->response($rateLimitJson('ABSENSI', 'Terlalu banyak permintaan dalam 1 menit.'));
        });

        RateLimiter::for('attendance-reset', function (Request $request) use ($rateLimitJson): Limit {
            return Limit::perMinute(10)
                ->by('attendance:reset:'.(string) $request->ip())
                ->response($rateLimitJson('RESET/PURGE', 'Terlalu sering menekan Reset atau Hapus Data.'));
        });
    }
}
