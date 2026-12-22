<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // HTTPS links behind a proxy that ends TLS
        if (str_starts_with((string) config('app.url'), 'https://') || config('app.force_https')) {
            URL::forceScheme('https');
        }

        // Installed in a sub-folder (APP_URL=https://example.com/leads): Livewire posts to that folder
        Livewire::setUpdateRoute(function ($handle) {
            $appPath = parse_url((string) config('app.url'), PHP_URL_PATH);
            $updatePath = trim($appPath ?? '', '/') . '/livewire/update';

            return Route::post($updatePath, $handle)->middleware('web');
        });

        // Landing page posts per IP address per dashboard (config/lead_dashboards.php)
        RateLimiter::for('lead-intake', fn (Request $request) => Limit::perMinute((int) config('lead_dashboards.rate_limit_per_minute', 20))
            ->by($request->ip() . '|' . $request->route('token')));
    }
}
