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
        $ronda = DB::transaction(function () use ($sala, $administrador) {
            $actual = Sala::whereKey($sala->id)->lockForUpdate()->firstOrFail();
            if ($actual->administrador_id !== $administrador->id || $administrador->sala_id !== $actual->id) {
                abort(403, 'Solo el administrador puede iniciar una ronda.');
            }
            if ($actual->rondas()->where('estado', 'apostando')->exists()) {
                throw ValidationException::withMessages(['sala' => 'Ya existe una ronda en curso.']);
            }
            $jugadores = $actual->jugadores()->orderBy('id')->lockForUpdate()->get();
            if ($jugadores->count() !== $actual->capacidad) {
                throw ValidationException::withMessages(['sala' => 'Espera a que se complete la sala.']);
            }
            foreach ($jugadores as $jugador) {
                if (! $jugador->listo || $jugador->ultima_conexion->lt(now()->subSeconds(config('ruleta.conexion_segundos')))) {
                    throw ValidationException::withMessages(['sala' => 'Todos deben estar conectados y marcarse como listos.']);
                }
                if ($jugador->saldo_centavos < config('ruleta.minimo_centavos')) {
                    throw ValidationException::withMessages(['sala' => $jugador->nombre.' no tiene saldo para otra ronda. Crea una nueva sala para reiniciar.']);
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
}
