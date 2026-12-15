<?php

namespace App\Services;

use App\Events\SalaActualizada;
use App\Exceptions\AccesoDenegadoException;
use App\Exceptions\JugadoresInsuficientesException;
use App\Exceptions\JugadoresNoListosException;
use App\Exceptions\RondaEnCursoException;
use App\Exceptions\SaldoInsuficienteException;
use App\Models\Jugador;
use App\Models\Ronda;
use App\Models\Sala;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Ciclo de vida de la ronda: abrirla y resolverla. Las plazas se delegan
 * en PresenciaService, que Laravel inyecta por el constructor.
 */
class RondaService
{
    public function __construct(private PresenciaService $presencia) {}

    public function iniciar(Sala $sala, Jugador $administrador): Ronda
    {
        $this->presencia->limpiarSala($sala);
        $ronda = DB::transaction(function () use ($sala, $administrador) {
            $actual = Sala::whereKey($sala->id)->lockForUpdate()->firstOrFail();
            if ($actual->administrador_id !== $administrador->id || $administrador->sala_id !== $actual->id || ! $administrador->fresh()->activo) {
                throw new AccesoDenegadoException('Solo el administrador puede iniciar una ronda.');
            }
            if ($actual->rondas()->where('estado', 'apostando')->exists()) {
                throw new RondaEnCursoException;
            }
            $jugadores = $actual->jugadores()->where('activo', true)->orderBy('id')->lockForUpdate()->get();
            if ($jugadores->count() < 2) {
                throw new JugadoresInsuficientesException;
            }
            foreach ($jugadores as $jugador) {
                if (! $jugador->listo || $jugador->ultima_conexion->lt(now()->subSeconds(config('ruleta.conexion_segundos')))) {
                    throw new JugadoresNoListosException;
                }
                if ($actual->ruleta()->usaDinero() && $jugador->saldo_centavos < config('ruleta.minimo_centavos')) {
                    throw new SaldoInsuficienteException($jugador->nombre.' debe recargar saldo o salir para continuar.', 'sala');
                }
            }

            return $actual->rondas()->create([
                'numero' => ($actual->rondas()->max('numero') ?? 0) + 1,
                'estado' => 'apostando',
                'cierra_en' => now()->addSeconds($actual->duracion_segundos),
            ]);
        }, 3);

        Log::channel('ruleta')->info('Ronda iniciada', ['sala' => $sala->codigo, 'ronda' => $ronda->numero, 'cierra_en' => $ronda->cierra_en->toIso8601String()]);
        SalaActualizada::notificar($sala->codigo);

        return $ronda;
    }

    public function resolver(Ronda $ronda): bool
    {
        $resultado = DB::transaction(function () use ($ronda) {
            $sala = Sala::whereKey($ronda->sala_id)->lockForUpdate()->firstOrFail();
            $actual = Ronda::whereKey($ronda->id)->lockForUpdate()->firstOrFail();
            if ($actual->estado !== 'apostando' || now()->lt($actual->cierra_en)) {
                return null;
            }

            // Todos los colores de la rueda de esta sala tienen la misma probabilidad.
            $tipo = $sala->ruleta();
            $colores = array_column($tipo->colores(), 'id');
            $ganador = $colores[random_int(0, count($colores) - 1)];
            $acertadas = $actual->apuestas()->where('color', $ganador)->orderBy('cupo')->lockForUpdate()->get();
            // Cada tipo liquida a su manera (Strategy): dinero, premio o penitencia/pase.
            $detalle = $tipo->liquidar($actual, $ganador, $acertadas);
            $actual->update([
                'estado' => 'resuelta', 'color_ganador' => $ganador, 'resuelta_en' => now(),
                'resultado_texto' => $tipo->color($ganador)['texto'],
            ]);
            Jugador::where('sala_id', $actual->sala_id)->update(['listo' => false]);

            return ['tipo' => $tipo->clave(), 'color' => $ganador, ...$detalle];
        }, 3);

        if ($resultado === null) {
            return false;
        }
        $codigo = Sala::findOrFail($ronda->sala_id)->codigo;
        Log::channel('ruleta')->info('Ronda resuelta', ['sala' => $codigo, 'ronda' => $ronda->numero, ...$resultado]);
        SalaActualizada::notificar($codigo);

        return true;
    }
}
