<?php

namespace App\Services;

use App\Events\SalaActualizada;
use App\Exceptions\AccesoDenegadoException;
use App\Exceptions\RecargaInvalidaException;
use App\Models\Jugador;
use App\Models\Recarga;
use App\Models\Sala;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Recargas del saldo simulado (solo casino). Un jugador pide una recarga y el
 * administrador la aprueba o la deniega; la del propio administrador se aplica directo.
 */
class RecargaService
{
    public function solicitar(Jugador $jugador, int $centavos): Recarga
    {
        $recarga = DB::transaction(function () use ($jugador, $centavos) {
            $sala = Sala::whereKey($jugador->sala_id)->lockForUpdate()->firstOrFail();
            if (! $sala->ruleta()->usaDinero()) {
                throw new RecargaInvalidaException('Esta ruleta se juega sin dinero.');
            }
            $actual = Jugador::whereKey($jugador->id)->lockForUpdate()->firstOrFail();
            // Recargar no ocupa una plaza ni permite apostar: el reingreso se valida aparte.
            if ($centavos < config('ruleta.minimo_centavos') || $actual->saldo_centavos + $centavos > config('ruleta.saldo_maximo_centavos')) {
                throw new RecargaInvalidaException;
            }
            if (Recarga::where('jugador_id', $actual->id)->where('estado', 'pendiente')->exists()) {
                throw new RecargaInvalidaException('Ya tienes una recarga esperando la aprobación del administrador.');
            }
            $esAdministrador = $sala->administrador_id === $actual->id && $actual->activo;
            if ($esAdministrador) {
                $actual->increment('saldo_centavos', $centavos);
            }

            return Recarga::create([
                'sala_id' => $sala->id, 'jugador_id' => $actual->id, 'centavos' => $centavos,
                'estado' => $esAdministrador ? 'aprobada' : 'pendiente', 'resuelta_por_id' => $esAdministrador ? $actual->id : null,
            ]);
        }, 3);

        $codigo = Sala::findOrFail($jugador->sala_id)->codigo;
        Log::channel('ruleta')->info($recarga->estado === 'aprobada' ? 'Recarga del administrador' : 'Recarga solicitada', [
            'sala' => $codigo, 'jugador' => $jugador->id, 'recarga' => $recarga->id, 'centavos' => $centavos,
        ]);
        SalaActualizada::notificar($codigo);

        return $recarga;
    }

    // Aprobar suma el saldo y marca la solicitud en la misma transacción; denegar solo la marca.
    public function responder(Jugador $administrador, int $recargaId, bool $aprobar): Recarga
    {
        $recarga = DB::transaction(function () use ($administrador, $recargaId, $aprobar) {
            $sala = Sala::whereKey($administrador->sala_id)->lockForUpdate()->firstOrFail();
            if ($sala->administrador_id !== $administrador->id || ! $administrador->fresh()->activo) {
                throw new AccesoDenegadoException('Solo el administrador puede aprobar o denegar recargas.');
            }
            $recarga = Recarga::whereKey($recargaId)->where('sala_id', $sala->id)->lockForUpdate()->first();
            if (! $recarga || $recarga->estado !== 'pendiente') {
                throw new RecargaInvalidaException('Esa recarga ya fue atendida.', 'recarga');
            }
            if ($aprobar) {
                $jugador = Jugador::whereKey($recarga->jugador_id)->lockForUpdate()->firstOrFail();
                if ($jugador->saldo_centavos + $recarga->centavos > config('ruleta.saldo_maximo_centavos')) {
                    throw new RecargaInvalidaException('Con esa recarga el jugador superaría $1.000.000.', 'recarga');
                }
                $jugador->increment('saldo_centavos', $recarga->centavos);
            }
            $recarga->update(['estado' => $aprobar ? 'aprobada' : 'denegada', 'resuelta_por_id' => $administrador->id]);

            return $recarga;
        }, 3);

        $codigo = Sala::findOrFail($administrador->sala_id)->codigo;
        Log::channel('ruleta')->info($aprobar ? 'Recarga aprobada' : 'Recarga denegada', [
            'sala' => $codigo, 'recarga' => $recarga->id, 'jugador' => $recarga->jugador_id,
            'centavos' => $recarga->centavos, 'administrador' => $administrador->id,
        ]);
        SalaActualizada::notificar($codigo);

        return $recarga;
    }
}
