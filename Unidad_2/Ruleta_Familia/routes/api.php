<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\JuegoController;
use App\Http\Controllers\SalaController;
use Illuminate\Support\Facades\Route;

// Prefijo /api. Sin sesión ni CSRF: la identidad sale del JWT firmado.
// El límite por minuto frena los intentos de adivinar contraseñas (ver AppServiceProvider).
Route::middleware('throttle:acceso')->group(function () {
    Route::post('/registro', [AuthController::class, 'registro']);
    Route::post('/login', [AuthController::class, 'login']);
});

Route::middleware('auth:api')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/refresh', [AuthController::class, 'refresh']);
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::get('/mis-salas', [SalaController::class, 'misSalas']);
    Route::post('/salas', [SalaController::class, 'crear']);
    Route::post('/salas/unirse', [SalaController::class, 'unirse']);

    Route::prefix('/salas/{sala:codigo}')->group(function () {
        Route::get('/estado', [SalaController::class, 'estado']);
        Route::post('/listo', [SalaController::class, 'listo']);
        Route::post('/volver', [SalaController::class, 'volver']);
        Route::post('/salir', [SalaController::class, 'salir']);
        // Solo quien creó la sala puede eliminarla.
        Route::post('/eliminar', [SalaController::class, 'eliminar']);
        // Salas privadas: solicitudes para entrar.
        Route::post('/solicitudes/{solicitud}/responder', [SalaController::class, 'responderSolicitud'])->whereNumber('solicitud');
        Route::post('/solicitud/cancelar', [SalaController::class, 'cancelarSolicitud']);
        Route::post('/jugadores/{jugador}/quitar', [SalaController::class, 'quitar']);
        Route::post('/iniciar', [JuegoController::class, 'iniciar']);
        Route::post('/apuestas', [JuegoController::class, 'apostar']);
        Route::post('/apuestas/{apuesta}/cancelar', [JuegoController::class, 'cancelar'])->whereNumber('apuesta');
        Route::post('/recargar', [JuegoController::class, 'recargar']);
        // Casino: el administrador aprueba o deniega las recargas pedidas por los jugadores.
        Route::post('/recargas/{recarga}/responder', [JuegoController::class, 'responderRecarga'])->whereNumber('recarga');
        // Versión familiar: editar premios/penitencias, pase de venganza y penitencias cumplidas.
        Route::post('/configurar', [SalaController::class, 'configurar']);
        Route::post('/venganza', [JuegoController::class, 'venganza']);
        Route::post('/castigos/{castigo}/cumplido', [JuegoController::class, 'cumplir'])->whereNumber('castigo');
    });
});
