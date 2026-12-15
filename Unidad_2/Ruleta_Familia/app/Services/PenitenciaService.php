<?php

namespace App\Services;

use App\Events\SalaActualizada;
use App\Exceptions\AccesoDenegadoException;
use App\Exceptions\PaseVenganzaException;
use App\Models\Castigo;
use App\Models\Jugador;
use App\Models\Sala;
use App\Services\Tipos\RuletaPenitencias;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Ruleta de penitencias: usar el pase de venganza (cobrar o salvar)
 * y marcar penitencias como cumplidas. Cada acción es una transacción.
 */
class PenitenciaService
{
    public const COBRAR = 'cobrar';

    public const SALVAR = 'salvar';

    public function usarPase(Jugador $jugador, string $accion, int $objetivoId, ?int $penitencia = null): Castigo
    {
        $castigo = DB::transaction(function () use ($jugador, $accion, $objetivoId, $penitencia) {
            $sala = Sala::whereKey($jugador->sala_id)->lockForUpdate()->firstOrFail();
            $tipo = $sala->ruleta();
            if (! $tipo instanceof RuletaPenitencias) {
                throw new PaseVenganzaException('Esta ruleta no tiene pases de venganza.');
            }
            if ($sala->rondas()->where('estado', 'apostando')->exists()) {
                throw new PaseVenganzaException('Usa el pase cuando termine la ronda.');
            }
            $actual = Jugador::whereKey($jugador->id)->lockForUpdate()->firstOrFail();
            if (! $actual->activo || $actual->expulsado) {
                throw new AccesoDenegadoException('Debes volver a entrar a la sala.');
            }
            if ($actual->pases_venganza < 1) {
                throw new PaseVenganzaException('No tienes pases de venganza. Se ganan cuando la ruleta cae en dorado.');
            }
            $objetivo = Jugador::whereKey($objetivoId)->where('sala_id', $sala->id)->where('activo', true)->first();
            if (! $objetivo) {
                throw new PaseVenganzaException('Elige a un jugador que esté en la sala.');
            }

            if ($accion === self::SALVAR) {
                $castigo = Castigo::where('sala_id', $sala->id)->where('jugador_id', $objetivo->id)
                    ->where('estado', 'pendiente')->latest('id')->lockForUpdate()->first();
                if (! $castigo) {
                    throw new PaseVenganzaException($objetivo->nombre.' no tiene penitencias pendientes.');
                }
                $castigo->update(['estado' => 'salvado', 'aplicado_por_id' => $actual->id]);
            } else {
                if ($objetivo->id === $actual->id) {
                    throw new PaseVenganzaException('No puedes cobrarte una penitencia a ti mismo.');
                }
                $lista = $tipo->penitencias();
                $texto = $penitencia !== null && isset($lista[$penitencia]) ? $lista[$penitencia] : $lista[random_int(0, count($lista) - 1)];
                $castigo = Castigo::create([
                    'sala_id' => $sala->id, 'jugador_id' => $objetivo->id, 'texto' => $texto,
                    'origen' => 'venganza', 'aplicado_por_id' => $actual->id,
                ]);
            }
            $actual->decrement('pases_venganza');

            return $castigo;
        }, 3);

        $codigo = Sala::findOrFail($jugador->sala_id)->codigo;
        Log::channel('ruleta')->info('Pase de venganza usado', ['sala' => $codigo, 'jugador' => $jugador->id, 'accion' => $accion, 'objetivo' => $objetivoId, 'texto' => $castigo->texto]);
        SalaActualizada::notificar($codigo);

        return $castigo;
    }

    // El administrador o la persona castigada marcan la penitencia como cumplida.
    public function cumplir(Jugador $jugador, int $castigoId): void
    {
        DB::transaction(function () use ($jugador, $castigoId) {
            $sala = Sala::whereKey($jugador->sala_id)->lockForUpdate()->firstOrFail();
            $castigo = Castigo::whereKey($castigoId)->where('sala_id', $sala->id)->lockForUpdate()->first();
            if (! $castigo || $castigo->estado !== 'pendiente') {
                throw new PaseVenganzaException('Esa penitencia ya no está pendiente.', 'castigo');
            }
            if ($sala->administrador_id !== $jugador->id && $castigo->jugador_id !== $jugador->id) {
                throw new AccesoDenegadoException('Solo el administrador o quien la recibió puede marcarla como cumplida.');
            }
            $castigo->update(['estado' => 'cumplido']);
        }, 3);

        $codigo = Sala::findOrFail($jugador->sala_id)->codigo;
        Log::channel('ruleta')->info('Penitencia cumplida', ['sala' => $codigo, 'castigo' => $castigoId, 'por' => $jugador->id]);
        SalaActualizada::notificar($codigo);
    }
}
