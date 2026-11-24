<?php

use App\Http\Controllers\JuegoController;
use App\Http\Controllers\SalaController;
use Illuminate\Support\Facades\Route;

Route::get('/', [SalaController::class, 'inicio'])->name('inicio');
Route::post('/salas', [SalaController::class, 'crear'])->name('salas.crear');
Route::post('/salas/unirse', [SalaController::class, 'unirse'])->name('salas.unirse');
Route::get('/salas/{sala:codigo}', [SalaController::class, 'mostrar'])->name('sala');
Route::get('/salas/{sala:codigo}/estado', [SalaController::class, 'estado']);
Route::post('/salas/{sala:codigo}/listo', [SalaController::class, 'listo']);
Route::post('/salas/{sala:codigo}/iniciar', [JuegoController::class, 'iniciar']);
Route::post('/salas/{sala:codigo}/apuestas', [JuegoController::class, 'apostar']);
