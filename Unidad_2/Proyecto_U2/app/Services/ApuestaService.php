<?php

namespace App\Services;

use App\Events\SalaActualizada;
use App\Exceptions\AccesoDenegadoException;
use App\Exceptions\ApuestaNoEncontradaException;
use App\Exceptions\ColorInvalidoException;
use App\Exceptions\ColorOcupadoException;
use App\Exceptions\RecargaInvalidaException;
use App\Exceptions\RondaCerradaException;
use App\Exceptions\SaldoInsuficienteException;
use App\Models\Apuesta;
use App\Models\Jugador;
use App\Models\Ronda;
use App\Models\Sala;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Movimientos de dinero simulado: apostar, rollback y recarga.
 * Cada operación es una transacción ACID: si una regla falla se lanza
 * una excepción propia y PostgreSQL deshace todo lo hecho dentro.
 */
class ApuestaService
{
    public function apostar(Jugador $jugador, int $rondaId, string $color, int $centavos): Apuesta
    {
        try {
            $apuesta = DB::transaction(function () use ($jugador, $rondaId, $color, $centavos) {
                // Todos los cambios del juego bloquean primero la misma sala (aislamiento).
                Sala::whereKey($jugador->sala_id)->lockForUpdate()->firstOrFail();
                $ronda = Ronda::whereKey($rondaId)->where('sala_id', $jugador->sala_id)->lockForUpdate()->first();
                $actual = Jugador::whereKey($jugador->id)->lockForUpdate()->firstOrFail();

                if (! $actual->activo || $actual->expulsado) {
                    throw new AccesoDenegadoException('Debes volver a entrar a la sala.');
                }

                if (! $ronda || $ronda->estado !== 'apostando' || now()->gte($ronda->cierra_en)) {
                    throw new RondaCerradaException;
                }
                if (! in_array($color, array_column(config('ruleta.colores'), 'id'), true)) {
                    throw new ColorInvalidoException;
                }
                if ($centavos < config('ruleta.minimo_centavos') || $centavos > $actual->saldo_centavos) {
                    throw new SaldoInsuficienteException('La apuesta mínima es $5 y no puede superar tu saldo.', 'monto');
                }
                if ($ronda->apuestas()->where('color', $color)->exists()) {
                    throw new ColorOcupadoException;
                }

                $actual->decrement('saldo_centavos', $centavos);

                return $ronda->apuestas()->create([
                    'jugador_id' => $actual->id,
                    'color' => $color,
                    'monto_centavos' => $centavos,
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // Última defensa (consistencia): la base rechazó un segundo dueño del color.
            throw new ColorOcupadoException;
        }

        $codigo = Sala::findOrFail($jugador->sala_id)->codigo;
        Log::channel('ruleta')->info('Apuesta confirmada', ['sala' => $codigo, 'jugador' => $jugador->id, 'color' => $color, 'centavos' => $centavos]);
        SalaActualizada::notificar($codigo);

        return $apuesta;
    }

    public function cancelar(Jugador $jugador, int $apuestaId): void
    {
        $apuesta = DB::transaction(function () use ($jugador, $apuestaId) {
            Sala::whereKey($jugador->sala_id)->lockForUpdate()->firstOrFail();
            $apuesta = Apuesta::whereKey($apuestaId)->where('jugador_id', $jugador->id)->first();
            if (! $apuesta) {
                throw new ApuestaNoEncontradaException;
            }
            $ronda = Ronda::whereKey($apuesta->ronda_id)->where('sala_id', $jugador->sala_id)->lockForUpdate()->firstOrFail();
            if ($ronda->estado !== 'apostando' || now()->gte($ronda->cierra_en)) {
                throw new RondaCerradaException('Solo puedes cancelar antes del cierre de apuestas.');
            }
            $actual = Jugador::whereKey($jugador->id)->lockForUpdate()->firstOrFail();
            if (! $actual->activo || $actual->expulsado) {
                throw new AccesoDenegadoException('Debes volver a entrar a la sala.');
            }
            $actual->increment('saldo_centavos', $apuesta->monto_centavos);
            $apuesta->delete();

            return $apuesta;
        }, 3);

        $codigo = Sala::findOrFail($jugador->sala_id)->codigo;
        Log::channel('ruleta')->info('Rollback de apuesta', ['sala' => $codigo, 'jugador' => $jugador->id, 'color' => $apuesta->color, 'centavos' => $apuesta->monto_centavos]);
        SalaActualizada::notificar($codigo);
    }

    public function recargar(Jugador $jugador, int $centavos): void
    {
        DB::transaction(function () use ($jugador, $centavos) {
            Sala::whereKey($jugador->sala_id)->lockForUpdate()->firstOrFail();
            $actual = Jugador::whereKey($jugador->id)->lockForUpdate()->firstOrFail();
            // Recargar no ocupa una plaza ni permite apostar: el reingreso se valida aparte.
            if ($centavos < config('ruleta.minimo_centavos') || $actual->saldo_centavos + $centavos > config('ruleta.saldo_maximo_centavos')) {
                throw new RecargaInvalidaException;
            }
            $actual->increment('saldo_centavos', $centavos);
        }, 3);

        $codigo = Sala::findOrFail($jugador->sala_id)->codigo;
        Log::channel('ruleta')->info('Recarga simulada', ['sala' => $codigo, 'jugador' => $jugador->id, 'centavos' => $centavos]);
        SalaActualizada::notificar($codigo);
    }
}
