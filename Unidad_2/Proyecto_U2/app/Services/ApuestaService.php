<?php

namespace App\Services;

use App\Events\SalaActualizada;
use App\Models\Apuesta;
use App\Models\Jugador;
use App\Models\Ronda;
use App\Models\Sala;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApuestaService
{
    public function apostar(Jugador $jugador, int $rondaId, string $color, int $centavos): Apuesta
    {
        $apuesta = DB::transaction(function () use ($jugador, $rondaId, $color, $centavos) {
            // Todos los cambios del juego bloquean primero la misma sala.
            Sala::whereKey($jugador->sala_id)->lockForUpdate()->firstOrFail();
            $ronda = Ronda::whereKey($rondaId)->where('sala_id', $jugador->sala_id)->lockForUpdate()->first();
            $actual = Jugador::whereKey($jugador->id)->lockForUpdate()->firstOrFail();

            abort_unless($actual->activo && ! $actual->expulsado, 403, 'Debes volver a entrar a la sala.');

            if (! $ronda || $ronda->estado !== 'apostando' || now()->gte($ronda->cierra_en)) {
                throw ValidationException::withMessages(['apuesta' => 'El tiempo de apuestas terminó o la ronda no es válida.']);
            }
            if (! in_array($color, array_column(config('ruleta.colores'), 'id'), true)) {
                throw ValidationException::withMessages(['color' => 'Selecciona un color válido.']);
            }
            if ($centavos < config('ruleta.minimo_centavos') || $centavos > $actual->saldo_centavos) {
                throw ValidationException::withMessages(['monto' => 'La apuesta mínima es $5 y no puede superar tu saldo.']);
            }
            if ($ronda->apuestas()->where('color', $color)->exists()) {
                throw ValidationException::withMessages(['color' => 'Ese color ya fue reservado por otro jugador.']);
            }

            $actual->decrement('saldo_centavos', $centavos);

            return $ronda->apuestas()->create([
                'jugador_id' => $actual->id,
                'color' => $color,
                'monto_centavos' => $centavos,
            ]);
        }, 3);

        SalaActualizada::notificar(Sala::findOrFail($jugador->sala_id)->codigo);

        return $apuesta;
    }

    public function cancelar(Jugador $jugador, int $apuestaId): void
    {
        DB::transaction(function () use ($jugador, $apuestaId) {
            Sala::whereKey($jugador->sala_id)->lockForUpdate()->firstOrFail();
            $apuesta = Apuesta::whereKey($apuestaId)->where('jugador_id', $jugador->id)->firstOrFail();
            $ronda = Ronda::whereKey($apuesta->ronda_id)->where('sala_id', $jugador->sala_id)->lockForUpdate()->firstOrFail();
            if ($ronda->estado !== 'apostando' || now()->gte($ronda->cierra_en)) {
                throw ValidationException::withMessages(['apuesta' => 'Solo puedes cancelar antes del cierre de apuestas.']);
            }
            $actual = Jugador::whereKey($jugador->id)->lockForUpdate()->firstOrFail();
            abort_unless($actual->activo && ! $actual->expulsado, 403);
            $actual->increment('saldo_centavos', $apuesta->monto_centavos);
            $apuesta->delete();
        }, 3);
        SalaActualizada::notificar(Sala::findOrFail($jugador->sala_id)->codigo);
    }

    public function recargar(Jugador $jugador, int $centavos): void
    {
        DB::transaction(function () use ($jugador, $centavos) {
            Sala::whereKey($jugador->sala_id)->lockForUpdate()->firstOrFail();
            $actual = Jugador::whereKey($jugador->id)->lockForUpdate()->firstOrFail();
            // Recargar no ocupa una plaza ni permite apostar: el reingreso se valida aparte.
            if ($centavos < 500 || $actual->saldo_centavos + $centavos > config('ruleta.saldo_maximo_centavos')) {
                throw ValidationException::withMessages(['monto' => 'Recarga desde $5 sin superar $1.000.000 de saldo simulado.']);
            }
            $actual->increment('saldo_centavos', $centavos);
        }, 3);
        SalaActualizada::notificar(Sala::findOrFail($jugador->sala_id)->codigo);
    }
}
