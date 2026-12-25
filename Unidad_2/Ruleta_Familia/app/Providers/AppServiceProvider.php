<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // En el hosting, el HTTPS termina en el proxy: los enlaces y recursos deben salir como https.
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        // Por correo, no por IP: en una misma casa o tras el proxy todos comparten IP.
        RateLimiter::for('acceso', fn (Request $request) => Limit::perMinute(10)
            ->by(mb_strtolower(is_string($request->input('email')) ? $request->input('email') : '').'|'.$request->ip())
            ->response(fn () => response()->json(['message' => 'Demasiados intentos. Espera un minuto y vuelve a probar.'], 429)));
    }
}
