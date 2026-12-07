<?php

namespace App\Services;

use App\Events\SalaActualizada;
use App\Models\Jugador;
use App\Models\Ronda;
use App\Models\Sala;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RondaService
{
    public function iniciar(Sala $sala, Jugador $administrador): Ronda
    {
        $this->limpiarSala($sala);
        $ronda = DB::transaction(function () use ($sala, $administrador) {
            $actual = Sala::whereKey($sala->id)->lockForUpdate()->firstOrFail();
            if ($actual->administrador_id !== $administrador->id || $administrador->sala_id !== $actual->id || ! $administrador->fresh()->activo) {
                abort(403, 'Solo el administrador puede iniciar una ronda.');
            }
            if ($actual->rondas()->where('estado', 'apostando')->exists()) {
                throw ValidationException::withMessages(['sala' => 'Ya existe una ronda en curso.']);
            }
            $jugadores = $actual->jugadores()->where('activo', true)->orderBy('id')->lockForUpdate()->get();
            if ($jugadores->count() < 2) {
                throw ValidationException::withMessages(['sala' => 'Se necesitan al menos dos jugadores.']);
            }
            foreach ($jugadores as $jugador) {
                if (! $jugador->listo || $jugador->ultima_conexion->lt(now()->subSeconds(config('ruleta.conexion_segundos')))) {
                    throw ValidationException::withMessages(['sala' => 'Todos deben estar conectados y marcarse como listos.']);
                }
                if ($jugador->saldo_centavos < config('ruleta.minimo_centavos')) {
                    throw ValidationException::withMessages(['sala' => $jugador->nombre.' debe recargar saldo o salir para continuar.']);
                }
            }

            return $actual->rondas()->create([
                'numero' => ($actual->rondas()->max('numero') ?? 0) + 1,
                'estado' => 'apostando',
                'cierra_en' => now()->addSeconds($actual->duracion_segundos),
            ]);
        }, 3);

        SalaActualizada::notificar($sala->codigo);

        return $ronda;
    }

    public function resolver(Ronda $ronda): bool
    {
        $resuelta = DB::transaction(function () use ($ronda) {
            Sala::whereKey($ronda->sala_id)->lockForUpdate()->firstOrFail();
            $actual = Ronda::whereKey($ronda->id)->lockForUpdate()->firstOrFail();
            if ($actual->estado !== 'apostando' || now()->lt($actual->cierra_en)) {
                return false;
            }

            $colores = array_column(config('ruleta.colores'), 'id');
            $ganador = $colores[random_int(0, count($colores) - 1)];
            $apuesta = $actual->apuestas()->where('color', $ganador)->first();
            if ($apuesta) {
                $jugador = Jugador::whereKey($apuesta->jugador_id)->lockForUpdate()->firstOrFail();
                $premio = $apuesta->monto_centavos * config('ruleta.multiplicador');
                $jugador->increment('saldo_centavos', $premio);
                $apuesta->update(['premio_centavos' => $premio]);
            }
            $actual->update(['estado' => 'resuelta', 'color_ganador' => $ganador, 'resuelta_en' => now()]);
            Jugador::where('sala_id', $actual->sala_id)->update(['listo' => false]);

            return true;
        }, 3);

        if ($resuelta) {
            SalaActualizada::notificar(Sala::findOrFail($ronda->sala_id)->codigo);
        }

        return $resuelta;
    }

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
        SalaActualizada::notificar($sala->codigo);
    }

    public function reincorporar(Sala $sala, Jugador $jugador): void
    {
        $this->limpiarSala($sala);
        DB::transaction(function () use ($sala, $jugador) {
            $actual = Sala::whereKey($sala->id)->lockForUpdate()->firstOrFail();
            $persona = Jugador::whereKey($jugador->id)->lockForUpdate()->firstOrFail();
            abort_unless($persona->sala_id === $actual->id, 403);
            if ($persona->saldo_centavos < config('ruleta.minimo_centavos')) {
                throw ValidationException::withMessages(['saldo' => 'Necesitas al menos $5 para volver. Recarga tu saldo simulado primero.']);
            }
            if (! $persona->activo && $actual->jugadores()->where('activo', true)->count() >= $actual->capacidad) {
                throw ValidationException::withMessages(['sala' => 'La sala está llena. Tu saldo se conserva; vuelve cuando haya espacio.']);
            }
            $persona->update(['activo' => true, 'expulsado' => false, 'listo' => false, 'ultima_conexion' => now()]);
            $this->reasignarAdministrador($actual);
        }, 3);
        SalaActualizada::notificar($sala->codigo);
    }

    private function reasignarAdministrador(Sala $sala): void
    {
        if (! $sala->jugadores()->whereKey($sala->administrador_id)->where('activo', true)->exists()) {
            $sala->update(['administrador_id' => $sala->jugadores()->where('activo', true)->orderBy('id')->value('id')]);
        }
    }
}
