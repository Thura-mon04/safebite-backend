<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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
        RateLimiter::for('feedback', function (Request $request): Limit {
            return Limit::perMinute(5)->by($request->ip())->response(
                fn (Request $request, array $headers) => response()->json([
                    'success' => false,
                    'message' => 'Too many feedback submissions. Please retry shortly.',
                ], 429, ['Retry-After' => $headers['Retry-After'] ?? '60']),
            );
        });

        RateLimiter::for('food-label-analysis', function (Request $request): Limit {
            return Limit::perMinute(10)->by($request->ip())->response(
                fn (Request $request, array $headers) => response()->json([
                    'success' => false,
                    'message' => 'Too many label scans. Please retry shortly.',
                ], 429, ['Retry-After' => $headers['Retry-After'] ?? '60']),
            );
        });

    }
}
