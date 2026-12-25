<?php

use App\Models\Ronda;
use App\Models\Sala;
use App\Services\EliminacionService;
use App\Services\PresenciaService;
use App\Services\RondaService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// Los servicios llegan por inyección: Laravel los crea desde su contenedor.
Artisan::command('ruleta:resolver', function (RondaService $rondas, PresenciaService $presencia) {
    Sala::whereHas('jugadores', fn ($q) => $q->where('activo', true))->each(fn (Sala $sala) => $presencia->limpiarSala($sala));
    Ronda::where('estado', 'apostando')->where('cierra_en', '<=', now())->each(function (Ronda $ronda) use ($rondas) {
        if ($rondas->resolver($ronda)) {
            $this->info("Ronda {$ronda->id} resuelta.");
        }
    });
})->purpose('Resolver las rondas vencidas y acreditar los premios una sola vez');

Artisan::command('ruleta:limpiar-salas', function (EliminacionService $eliminacion) {
    $this->info($eliminacion->eliminarEnDesuso().' sala(s) eliminadas por desuso.');
})->purpose('Eliminar las salas que llevan horas sin nadie conectado');

// Para el hosting gratuito (poca CPU): un solo proceso hace lo mismo que el
// Scheduler, sin arrancar PHP de nuevo cada segundo.
Artisan::command('ruleta:vigilar', function () {
    $limpieza = 0;
    while (true) {
        try {
            $this->callSilently('ruleta:resolver');
            if (time() - $limpieza >= 300) {
                $limpieza = time();
                $this->callSilently('ruleta:limpiar-salas');
            }
        } catch (Throwable $error) {
            // Por ejemplo, la base se está despertando: se registra y se reintenta.
            report($error);
            DB::purge();
            sleep(4);
        }
        sleep(1);
    }
})->purpose('Resolver rondas y limpiar salas en un proceso continuo');

// La transacción de RondaService evita resolver/pagar dos veces, incluso
// si hay ejecuciones simultáneas. No dependemos de un candado en caché
// que podría quedar retenido después de detener un contenedor.
Schedule::command('ruleta:resolver')->everySecond();
Schedule::command('ruleta:limpiar-salas')->everyFiveMinutes();
