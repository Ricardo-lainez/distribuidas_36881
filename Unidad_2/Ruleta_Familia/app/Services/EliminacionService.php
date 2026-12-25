<?php

namespace App\Services;

use App\Events\SalaActualizada;
use App\Exceptions\AccesoDenegadoException;
use App\Exceptions\RondaEnCursoException;
use App\Models\Apuesta;
use App\Models\Recarga;
use App\Models\Sala;
use App\Models\SolicitudIngreso;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Borrado de salas: el que pide su dueño y el automático de las salas en
 * desuso. En los dos casos se borra todo lo de la sala o nada (ACID).
 */
class EliminacionService
{
    public function eliminarPorDueno(Sala $destino, User $usuario): void
    {
        DB::transaction(function () use ($destino, $usuario) {
            $sala = Sala::whereKey($destino->id)->lockForUpdate()->firstOrFail();
            if (! $sala->esDe($usuario->id)) {
                throw new AccesoDenegadoException('Solo quien creó la sala puede eliminarla.');
            }
            if ($sala->rondas()->where('estado', 'apostando')->exists()) {
                throw new RondaEnCursoException('Espera a que termine la ronda para eliminar la sala.');
            }
            $this->borrar($sala);
        }, 3);
        Log::channel('ruleta')->info('Sala eliminada por su dueño', ['sala' => $destino->codigo, 'usuario' => $usuario->id]);
        SalaActualizada::notificar($destino->codigo);
    }

    // En desuso: nadie ha estado conectado durante las últimas horas (config ruleta.desuso_horas).
    public function eliminarEnDesuso(): int
    {
        $eliminadas = 0;
        foreach ($this->enDesuso(Sala::query())->pluck('codigo', 'id') as $id => $codigo) {
            $borrada = DB::transaction(function () use ($id) {
                Sala::whereKey($id)->lockForUpdate()->first();
                // Se comprueba otra vez con la sala bloqueada: alguien pudo volver justo ahora.
                $sala = $this->enDesuso(Sala::whereKey($id))->first();
                if (! $sala) {
                    return false;
                }
                $this->borrar($sala);

                return true;
            }, 3);
            if ($borrada) {
                $eliminadas++;
                Log::channel('ruleta')->info('Sala eliminada por desuso', ['sala' => $codigo, 'horas' => config('ruleta.desuso_horas')]);
                SalaActualizada::notificar($codigo);
            }
        }

        return $eliminadas;
    }

    private function enDesuso(Builder $salas): Builder
    {
        $limite = now()->subHours(config('ruleta.desuso_horas'));

        return $salas->where('created_at', '<=', $limite)
            ->whereDoesntHave('jugadores', fn ($q) => $q->where('ultima_conexion', '>', $limite));
    }

    // De las tablas hijas a la sala, porque las apuestas y castigos apuntan a jugadores sin borrado en cascada.
    private function borrar(Sala $sala): void
    {
        Apuesta::whereIn('ronda_id', $sala->rondas()->select('id'))->delete();
        $sala->castigos()->delete();
        Recarga::where('sala_id', $sala->id)->delete();
        SolicitudIngreso::where('sala_id', $sala->id)->delete();
        $sala->rondas()->delete();
        $sala->update(['administrador_id' => null]);
        $sala->jugadores()->delete();
        $sala->delete();
    }
}
