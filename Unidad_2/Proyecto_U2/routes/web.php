<?php

use App\Http\Controllers\JuegoController;
use App\Http\Controllers\SalaController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', [SalaController::class, 'inicio'])->name('inicio');
Route::get('/sesion/csrf', function (Request $request) {
    return response()->json(['token' => csrf_token(), 'jugador_id' => $request->session()->get('jugador_id')])->header('Cache-Control', 'no-store');
});
Route::post('/salas', [SalaController::class, 'crear'])->name('salas.crear');
Route::post('/salas/unirse', [SalaController::class, 'unirse'])->name('salas.unirse');
Route::get('/salas/{sala:codigo}', [SalaController::class, 'mostrar'])->name('sala');
Route::get('/salas/{sala:codigo}/estado', [SalaController::class, 'estado']);
Route::post('/salas/{sala:codigo}/listo', [SalaController::class, 'listo']);
Route::post('/salas/{sala:codigo}/iniciar', [JuegoController::class, 'iniciar']);
Route::post('/salas/{sala:codigo}/apuestas', [JuegoController::class, 'apostar']);
Route::post('/salas/{sala:codigo}/apuestas/{apuesta}/cancelar', [JuegoController::class, 'cancelar'])->whereNumber('apuesta');
Route::post('/salas/{sala:codigo}/recargar', [JuegoController::class, 'recargar']);
Route::post('/salas/{sala:codigo}/volver', [SalaController::class, 'volver']);
Route::post('/salas/{sala:codigo}/salir', [SalaController::class, 'salir']);
Route::post('/salas/{sala:codigo}/jugadores/{jugador}/quitar', [SalaController::class, 'quitar']);
