<?php

namespace App\Services;

use App\Events\SalaActualizada;
use App\Exceptions\AccesoDenegadoException;
use App\Exceptions\NombreRepetidoException;
use App\Exceptions\SalaLlenaException;
use App\Exceptions\SolicitudIngresoException;
use App\Models\Jugador;
use App\Models\Sala;
use App\Models\SolicitudIngreso;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Entrada de jugadores nuevos. En una sala pública se ocupa la plaza al
 * instante; en una privada queda una solicitud que el dueño (o el
 * administrador de turno) aprueba o deniega.
 */
class IngresoService
{
    // Entrada directa: valida la plaza y crea el jugador en la misma transacción.
    public function entrar(Sala $destino, User $usuario, int $centavos): void
    {
        DB::transaction(function () use ($destino, $usuario, $centavos) {
            $sala = Sala::whereKey($destino->id)->lockForUpdate()->firstOrFail();
            $this->ocuparPlaza($sala, $usuario, $centavos);
        }, 3);
        Log::channel('ruleta')->info('Jugador se unió', ['sala' => $destino->codigo, 'usuario' => $usuario->id]);
        SalaActualizada::notificar($destino->codigo);
    }

    public function solicitar(Sala $destino, User $usuario, int $centavos): void
    {
        DB::transaction(function () use ($destino, $usuario, $centavos) {
            $sala = Sala::whereKey($destino->id)->lockForUpdate()->firstOrFail();
            $this->validarPlaza($sala, $usuario);
            // Una fila por persona y sala: volver a pedir reutiliza la misma.
            SolicitudIngreso::updateOrCreate(
                ['sala_id' => $sala->id, 'user_id' => $usuario->id],
                ['saldo_centavos' => $centavos, 'estado' => 'pendiente'],
            );
        }, 3);
        Log::channel('ruleta')->info('Solicitud de ingreso', ['sala' => $destino->codigo, 'usuario' => $usuario->id]);
        SalaActualizada::notificar($destino->codigo);
    }

    // Aprobar crea al jugador y marca la solicitud juntos: si la sala está llena, no cambia nada.
    public function responder(Sala $destino, Jugador $responsable, int $solicitudId, bool $aprobar): SolicitudIngreso
    {
        $solicitud = DB::transaction(function () use ($destino, $responsable, $solicitudId, $aprobar) {
            $sala = Sala::whereKey($destino->id)->lockForUpdate()->firstOrFail();
            if (! $this->puedeAutorizar($sala, $responsable->fresh())) {
                throw new AccesoDenegadoException('Solo el dueño o el administrador puede autorizar la entrada.');
            }
            $solicitud = SolicitudIngreso::whereKey($solicitudId)->where('sala_id', $sala->id)->lockForUpdate()->first();
            if (! $solicitud || $solicitud->estado !== 'pendiente') {
                throw new SolicitudIngresoException;
            }
            if ($aprobar) {
                $this->ocuparPlaza($sala, $solicitud->usuario, $solicitud->saldo_centavos);
            }
            $solicitud->update(['estado' => $aprobar ? 'aprobada' : 'denegada']);

            return $solicitud;
        }, 3);
        Log::channel('ruleta')->info($aprobar ? 'Ingreso aprobado' : 'Ingreso denegado', [
            'sala' => $destino->codigo, 'usuario' => $solicitud->user_id, 'responsable' => $responsable->id,
        ]);
        SalaActualizada::notificar($destino->codigo);

        return $solicitud;
    }

    // Quien pidió entrar puede arrepentirse mientras nadie haya respondido.
    public function cancelar(Sala $sala, User $usuario): void
    {
        $borradas = SolicitudIngreso::where('sala_id', $sala->id)->where('user_id', $usuario->id)->where('estado', 'pendiente')->delete();
        if (! $borradas) {
            throw new SolicitudIngresoException;
        }
        SalaActualizada::notificar($sala->codigo);
    }

    public function puedeAutorizar(Sala $sala, Jugador $jugador): bool
    {
        return $jugador->sala_id === $sala->id && $jugador->activo
            && ($jugador->id === $sala->administrador_id || $sala->esDe($jugador->user_id));
    }

    // Se llama siempre con la sala ya bloqueada (lockForUpdate).
    private function ocuparPlaza(Sala $sala, User $usuario, int $centavos): void
    {
        $this->validarPlaza($sala, $usuario);
        $jugador = $sala->jugadores()->create([
            'user_id' => $usuario->id, 'nombre' => $usuario->name,
            'saldo_centavos' => $centavos, 'ultima_conexion' => now(),
        ]);
        if (! $sala->administrador_id) {
            $sala->update(['administrador_id' => $jugador->id]);
        }
    }

    private function validarPlaza(Sala $sala, User $usuario): void
    {
        if ($sala->jugadores()->where('activo', true)->count() >= $sala->capacidad) {
            throw new SalaLlenaException('La sala está completa.', 'codigo');
        }
        if ($sala->jugadores()->whereRaw('LOWER(nombre) = ?', [mb_strtolower($usuario->name)])->exists()) {
            throw new NombreRepetidoException;
        }
    }
}
