<?php

use App\Http\Controllers\SalaController;
use Illuminate\Support\Facades\Route;

// Solo páginas. Todas las acciones del juego van por routes/api.php con JWT.
Route::get('/', [SalaController::class, 'inicio'])->name('inicio');
Route::get('/salas/{sala:codigo}', [SalaController::class, 'mostrar'])->name('sala');
