<?php

namespace App\Services;

use App\Events\SalaActualizada;
use App\Exceptions\JugadorExpulsadoException;
use App\Exceptions\SalaLlenaException;
use App\Exceptions\SaldoInsuficienteException;
use App\Models\Jugador;
use App\Models\Sala;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Plazas de la sala: quién está presente, quién sale, quién vuelve y
 * quién es el administrador. No toca dinero ni rondas.
 */
class PresenciaService
{
    // Las plazas se liberan sin borrar jugadores ni sus apuestas históricas.
    public function limpiarSala(Sala $sala): void
    {
        $cambio = DB::transaction(function () use ($sala) {
            $actual = Sala::whereKey($sala->id)->lockForUpdate()->firstOrFail();
            $limite = now()->subSeconds(config('ruleta.conexion_segundos') + 30);
            $cambio = $actual->jugadores()->where('activo', true)->where('ultima_conexion', '<=', $limite)
                ->update(['activo' => false, 'listo' => false]);
            $this->reasignarAdministrador($actual);

            return $cambio;
        }, 3);
        if ($cambio) {
            Log::channel('ruleta')->info('Jugadores retirados por inactividad', ['sala' => $sala->codigo, 'cantidad' => $cambio]);
            SalaActualizada::notificar($sala->codigo);
        }
    }

    public function retirar(Sala $sala, Jugador $jugador, ?Jugador $administrador = null): void
    {
        DB::transaction(function () use ($sala, $jugador, $administrador) {
            $actual = Sala::whereKey($sala->id)->lockForUpdate()->firstOrFail();
            abort_unless($jugador->sala_id === $actual->id, 403);
            if ($administrador) {
                abort_unless($administrador->id === $actual->administrador_id && $administrador->fresh()->activo && $administrador->id !== $jugador->id, 403);
            }
            $jugador->update(['activo' => false, 'listo' => false, 'expulsado' => $administrador !== null]);
            $this->reasignarAdministrador($actual);
        }, 3);
        Log::channel('ruleta')->info($administrador ? 'Jugador expulsado' : 'Jugador salió', [
            'sala' => $sala->codigo, 'jugador' => $jugador->id, 'administrador' => $administrador?->id,
        ]);
        SalaActualizada::notificar($sala->codigo);
    }

    public function reincorporar(Sala $sala, Jugador $jugador): void
    {
        $this->limpiarSala($sala);
        DB::transaction(function () use ($sala, $jugador) {
            $actual = Sala::whereKey($sala->id)->lockForUpdate()->firstOrFail();
            $persona = Jugador::whereKey($jugador->id)->lockForUpdate()->firstOrFail();
            abort_unless($persona->sala_id === $actual->id, 403);
            if ($persona->expulsado) {
                throw new JugadorExpulsadoException;
            }
            if ($persona->saldo_centavos < config('ruleta.minimo_centavos')) {
                throw new SaldoInsuficienteException('Necesitas al menos $5 para volver. Recarga tu saldo simulado primero.');
            }
            if (! $persona->activo && $actual->jugadores()->where('activo', true)->count() >= $actual->capacidad) {
                throw new SalaLlenaException;
            }
            $persona->update(['activo' => true, 'listo' => false, 'ultima_conexion' => now()]);
            $this->reasignarAdministrador($actual);
        }, 3);
        Log::channel('ruleta')->info('Jugador volvió a la sala', ['sala' => $sala->codigo, 'jugador' => $jugador->id]);
        SalaActualizada::notificar($sala->codigo);
    }

    private function reasignarAdministrador(Sala $sala): void
    {
        if (! $sala->jugadores()->whereKey($sala->administrador_id)->where('activo', true)->exists()) {
            $sala->update(['administrador_id' => $sala->jugadores()->where('activo', true)->orderBy('id')->value('id')]);
        }
    }
}
