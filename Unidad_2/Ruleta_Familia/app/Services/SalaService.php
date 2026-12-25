<?php

namespace App\Services;

use App\Events\SalaActualizada;
use App\Exceptions\AccesoDenegadoException;
use App\Exceptions\RondaEnCursoException;
use App\Exceptions\SalaNoEncontradaException;
use App\Exceptions\SaldoInicialInvalidoException;
use App\Exceptions\SaldoInsuficienteException;
use App\Models\Jugador;
use App\Models\Sala;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Reglas de la sala: crearla, unirse, quién participa, marcar "listo" y
 * editar premios/penitencias. El controlador solo valida el formato de la
 * petición y responde; todas las decisiones de negocio se toman aquí.
 */
class SalaService
{
    // Resultados posibles de unirse a una sala.
    public const NUEVO = 'nuevo';

    public const REINGRESO = 'reingreso';

    public const PENDIENTE = 'pendiente';

    public function __construct(private PresenciaService $presencia, private IngresoService $ingresos) {}

    // Crea la sala y su administrador juntos: o se guardan los dos o ninguno (ACID).
    public function crear(User $usuario, array $opciones, ?int $centavos): Sala
    {
        $opciones['tipo'] ??= 'casino';
        // Solo la ruleta casino usa saldo; premios y penitencias se juegan sin dinero.
        $centavos = $opciones['tipo'] === 'casino' ? $this->saldoInicial($centavos) : 0;
        // Saldo igual: el monto del creador queda guardado como saldo inicial de todos.
        $opciones['saldo_inicial_centavos'] = $opciones['tipo'] === 'casino' && ($opciones['saldo_igual'] ?? false) ? $centavos : null;
        unset($opciones['saldo_igual']);
        $sala = DB::transaction(function () use ($opciones, $usuario, $centavos) {
            do {
                $codigo = Str::upper(Str::random(6));
            } while (Sala::where('codigo', $codigo)->exists());
            $sala = Sala::create(['codigo' => $codigo, 'propietario_id' => $usuario->id, ...$opciones]);
            $jugador = $sala->jugadores()->create([
                'user_id' => $usuario->id, 'nombre' => $usuario->name,
                'saldo_centavos' => $centavos, 'ultima_conexion' => now(),
            ]);
            $sala->update(['administrador_id' => $jugador->id]);

            return $sala;
        }, 3);
        Log::channel('ruleta')->info('Sala creada', ['sala' => $sala->codigo, 'usuario' => $usuario->id, 'tipo' => $sala->tipo, 'publica' => $sala->publica, 'saldo_igual' => $sala->saldo_inicial_centavos]);

        return $sala;
    }

    public function buscar(string $codigo): Sala
    {
        return Sala::where('codigo', $codigo)->first() ?? throw new SalaNoEncontradaException;
    }

    /**
     * Une al usuario a la sala: NUEVO si ocupó una plaza, REINGRESO si recuperó
     * su jugador anterior (con su saldo) o PENDIENTE si la sala es privada y
     * falta que el dueño apruebe su entrada.
     */
    public function unirse(User $usuario, Sala $destino, ?int $centavos): string
    {
        $anterior = $destino->jugadores()->where('user_id', $usuario->id)->first();
        if ($anterior) {
            if (! $anterior->activo) {
                $this->presencia->reincorporar($destino, $anterior);
            }

            return self::REINGRESO;
        }

        // Sin dinero: 0. Saldo igual: el que fijó el creador. Si no, el que escribe cada jugador.
        $centavos = ! $destino->ruleta()->usaDinero() ? 0 : ($destino->saldo_inicial_centavos ?? $this->saldoInicial($centavos));
        $this->presencia->limpiarSala($destino);
        // Privada: el jugador se crea recién cuando el dueño lo aprueba.
        if (! $destino->publica && ! $destino->esDe($usuario->id)) {
            $this->ingresos->solicitar($destino, $usuario, $centavos);

            return self::PENDIENTE;
        }
        $this->ingresos->entrar($destino, $usuario, $centavos);

        return self::NUEVO;
    }

    // La identidad sale del token (claim "sub"), nunca de datos enviados por el cliente.
    public function participante(Sala $sala, ?int $userId, bool $requiereActivo = false): Jugador
    {
        $jugador = $sala->jugadores()->where('user_id', $userId)->first();
        if (! $jugador) {
            throw new AccesoDenegadoException('No perteneces a esta sala. Únete con el código desde la página principal.');
        }
        if ($requiereActivo && (! $jugador->activo || $jugador->expulsado)) {
            throw new AccesoDenegadoException('Debes volver a entrar a esta sala.');
        }

        return $jugador;
    }

    public function marcarListo(Sala $sala, Jugador $jugador, bool $listo): void
    {
        DB::transaction(function () use ($sala, $jugador, $listo) {
            Sala::whereKey($sala->id)->lockForUpdate()->firstOrFail();
            if (! $jugador->fresh()->activo) {
                throw new AccesoDenegadoException('Debes volver a entrar.');
            }
            if ($sala->rondas()->where('estado', 'apostando')->exists()) {
                throw new RondaEnCursoException('Espera a que termine la ronda.');
            }
            if ($listo && $sala->ruleta()->usaDinero() && $jugador->saldo_centavos < config('ruleta.minimo_centavos')) {
                throw new SaldoInsuficienteException('No tienes saldo suficiente para participar.', 'saldo');
            }
            $jugador->update(['listo' => $listo, 'ultima_conexion' => now()]);
        }, 3);
        SalaActualizada::notificar($sala->codigo);
    }

    // El administrador cambia premios o penitencias entre rondas.
    public function configurar(Sala $sala, Jugador $jugador, ?array $textos): void
    {
        DB::transaction(function () use ($sala, $jugador, $textos) {
            $actual = Sala::whereKey($sala->id)->lockForUpdate()->firstOrFail();
            if ($actual->administrador_id !== $jugador->id) {
                throw new AccesoDenegadoException('Solo el administrador puede cambiar la ruleta.');
            }
            if ($actual->rondas()->where('estado', 'apostando')->exists()) {
                throw new RondaEnCursoException('Espera a que termine la ronda para editar.', 'textos');
            }
            $actual->update(['textos' => $textos]);
        }, 3);
        Log::channel('ruleta')->info('Ruleta editada', ['sala' => $sala->codigo, 'administrador' => $jugador->id, 'textos' => count($textos ?? [])]);
        SalaActualizada::notificar($sala->codigo);
    }

    // Regla de negocio del saldo simulado inicial: entre $5 y $1.000.000.
    private function saldoInicial(?int $centavos): int
    {
        if ($centavos === null) {
            throw new SaldoInicialInvalidoException('Ingresa tu saldo inicial.');
        }
        if ($centavos < config('ruleta.minimo_centavos') || $centavos > config('ruleta.saldo_maximo_centavos')) {
            throw new SaldoInicialInvalidoException;
        }

        return $centavos;
    }
}
