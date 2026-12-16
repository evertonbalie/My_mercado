<?php

namespace App\Providers;

use App\Http\Middleware\ExigirApiKey;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Limite por token (ou por IP, quando não há token): API_RATE_LIMIT requisições por minuto
        RateLimiter::for('api', function (Request $request) {
            $cliente = $request->attributes->get(ExigirApiKey::CLIENTE) ?? 'ip:' . $request->ip();

            return Limit::perMinute(max(1, (int) config('mercado.rate_limit')))->by($cliente);
        });
    }
}
