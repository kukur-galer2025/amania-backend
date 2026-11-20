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
        // Rate limit chatbot: batas per menit dikelola admin (AI Assistant > Pengaturan), per IP.
        RateLimiter::for('ai-chat', function (Request $request) {
            $perMinute = (int) (\App\Models\AiSetting::current()['rate_limit_per_minute'] ?? 20);

            return Limit::perMinute(max(1, $perMinute))->by($request->ip());
        });
    }
}
