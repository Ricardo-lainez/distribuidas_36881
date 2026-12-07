<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(function (Response $response) {
            if ($response->getStatusCode() !== 419) {
                return $response;
            }
            if (request()->expectsJson()) {
                return response()->json(['message' => 'El formulario venció. Actualiza la sesión e inténtalo nuevamente.'], 419);
            }

            return redirect()->route('inicio')->withInput(request()->except('_token'))
                ->with('aviso', 'El formulario había vencido. Conservamos tus datos; revisa y vuelve a enviarlo.');
        });
    })->create();
