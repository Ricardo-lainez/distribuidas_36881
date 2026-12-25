<?php

use App\Models\Sala;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Token ausente, alterado o vencido: 401 en español para que el cliente vuelva al login.
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['message' => 'Inicia sesión para continuar. Tu token no es válido o venció.'], 401);
            }
        });
        // Sala eliminada (por su dueño o por desuso): aviso claro en lugar del 404 genérico.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            $previa = $e->getPrevious();
            if (! $previa instanceof ModelNotFoundException || $previa->getModel() !== Sala::class) {
                return null;
            }
            $mensaje = 'Esta sala ya no existe: su dueño la eliminó o pasó mucho tiempo sin uso.';

            return $request->is('api/*') || $request->expectsJson()
                ? response()->json(['message' => $mensaje], 404)
                : redirect()->route('inicio', ['aviso' => $mensaje]);
        });
        // Página expirada (419): solo aplica si algún formulario web usa CSRF.
        $exceptions->respond(function (Response $response) {
            if ($response->getStatusCode() !== 419) {
                return $response;
            }
            if (request()->expectsJson()) {
                return response()->json(['message' => 'El formulario venció. Actualiza la página e inténtalo nuevamente.'], 419);
            }

            return redirect()->route('inicio')->with('aviso', 'El formulario había vencido. Vuelve a intentarlo.');
        });
    })->create();
