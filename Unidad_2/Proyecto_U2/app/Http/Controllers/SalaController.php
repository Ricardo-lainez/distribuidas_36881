<?php

namespace App\Http\Controllers;

use App\Events\SalaActualizada;
use App\Models\Jugador;
use App\Models\Sala;
use App\Services\PresenciaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SalaController extends Controller
{
    // Laravel resuelve el servicio desde su contenedor (inversión de dependencias).
    public function __construct(private PresenciaService $presencia) {}

    // Página pública: el directorio de salas no depende del usuario.
    public function inicio()
    {
        $publicas = Sala::where('publica', true)->whereDoesntHave('rondas', fn ($q) => $q->where('estado', 'apostando'))
            ->withCount(['jugadores as presentes' => fn ($q) => $q->where('activo', true)])->latest()->limit(50)->get()
            ->filter(fn ($sala) => $sala->presentes > 0 && $sala->presentes < $sala->capacidad);

        return response()->view('inicio', ['publicas' => $publicas])->header('Cache-Control', 'no-store');
    }

    // Salas en las que el usuario autenticado tiene un jugador.
    public function misSalas(): JsonResponse
    {
        $salas = Sala::whereHas('jugadores', fn ($q) => $q->where('user_id', auth('api')->id()))
            ->latest('updated_at')->limit(12)->get(['codigo', 'publica', 'capacidad']);

        return response()->json(['salas' => $salas]);
    }

    public function crear(Request $request): JsonResponse
    {
        $centavos = $this->saldoInicial($request);
        $opciones = $request->validate([
            'capacidad' => ['required', 'integer', 'between:2,10'],
            'duracion_segundos' => ['required', 'integer', 'in:15,30,45,60'],
            'publica' => ['sometimes', 'boolean'],
        ]);
        $usuario = auth('api')->user();
        $sala = DB::transaction(function () use ($opciones, $usuario, $centavos) {
            do {
                $codigo = Str::upper(Str::random(6));
            } while (Sala::where('codigo', $codigo)->exists());
            $sala = Sala::create(['codigo' => $codigo, ...$opciones]);
            $jugador = $sala->jugadores()->create([
                'user_id' => $usuario->id, 'nombre' => $usuario->name,
                'saldo_centavos' => $centavos, 'ultima_conexion' => now(),
            ]);
            $sala->update(['administrador_id' => $jugador->id]);

            return $sala;
        });
        Log::channel('ruleta')->info('Sala creada', ['sala' => $sala->codigo, 'usuario' => $usuario->id, 'publica' => $sala->publica]);

        return response()->json(['codigo' => $sala->codigo, 'url' => route('sala', $sala->codigo)], 201);
    }

    public function unirse(Request $request): JsonResponse
    {
        if (is_string($request->input('codigo'))) {
            $request->merge(['codigo' => Str::upper(trim($request->input('codigo')))]);
        }
        $request->validate(['codigo' => ['required', 'alpha_num:ascii', 'size:6']]);
        $usuario = auth('api')->user();
        $destino = Sala::where('codigo', $request->input('codigo'))->first();
        if (! $destino) {
            throw ValidationException::withMessages(['codigo' => 'No existe una sala con ese código.']);
        }

        // El mismo usuario recupera su jugador, su saldo y su estado (incluida una expulsión).
        $anterior = $destino->jugadores()->where('user_id', $usuario->id)->first();
        if ($anterior) {
            if (! $anterior->activo) {
                $this->presencia->reincorporar($destino, $anterior);
            }

            return response()->json(['codigo' => $destino->codigo, 'url' => route('sala', $destino->codigo)]);
        }

        $centavos = $this->saldoInicial($request);
        $this->presencia->limpiarSala($destino);
        DB::transaction(function () use ($destino, $usuario, $centavos) {
            $sala = Sala::whereKey($destino->id)->lockForUpdate()->firstOrFail();
            if ($sala->jugadores()->where('activo', true)->count() >= $sala->capacidad) {
                throw ValidationException::withMessages(['codigo' => 'La sala está completa.']);
            }
            if ($sala->jugadores()->whereRaw('LOWER(nombre) = ?', [mb_strtolower($usuario->name)])->exists()) {
                throw ValidationException::withMessages(['codigo' => 'Ya hay un jugador con tu nombre en esa sala.']);
            }
            $jugador = $sala->jugadores()->create([
                'user_id' => $usuario->id, 'nombre' => $usuario->name,
                'saldo_centavos' => $centavos, 'ultima_conexion' => now(),
            ]);
            if (! $sala->administrador_id) {
                $sala->update(['administrador_id' => $jugador->id]);
            }
        });
        Log::channel('ruleta')->info('Jugador se unió', ['sala' => $destino->codigo, 'usuario' => $usuario->id]);
        SalaActualizada::notificar($destino->codigo);

        return response()->json(['codigo' => $destino->codigo, 'url' => route('sala', $destino->codigo)], 201);
    }

    // Solo la página; los datos llegan por /api con el token.
    public function mostrar(Sala $sala)
    {
        return response()->view('sala', ['sala' => $sala])->header('Cache-Control', 'no-store');
    }

    public function estado(Sala $sala): JsonResponse
    {
        $this->presencia->limpiarSala($sala);
        $sala->refresh();
        $jugador = $this->participante($sala);
        if ($jugador->activo) {
            $jugador->update(['ultima_conexion' => now()]);
        }
        $ronda = $sala->rondas()->latest('numero')->with('apuestas.jugador')->first();
        $jugadores = $sala->jugadores()->where('activo', true)->orderBy('id')->get();

        return response()->json([
            'servidor_ahora' => now()->toIso8601String(),
            'sala' => ['codigo' => $sala->codigo, 'capacidad' => $sala->capacidad, 'duracion' => $sala->duracion_segundos, 'publica' => $sala->publica],
            'yo' => ['id' => $jugador->id, 'nombre' => $jugador->nombre, 'saldo_centavos' => $jugador->saldo_centavos, 'listo' => $jugador->listo, 'administrador' => $sala->administrador_id === $jugador->id, 'activo' => $jugador->activo, 'expulsado' => $jugador->expulsado],
            'jugadores' => $jugadores->map(fn ($item) => [
                'id' => $item->id, 'nombre' => $item->nombre, 'listo' => $item->listo,
                'conectado' => $item->ultima_conexion->gte(now()->subSeconds(config('ruleta.conexion_segundos'))),
                'administrador' => $item->id === $sala->administrador_id,
                'puede_apostar' => $item->saldo_centavos >= config('ruleta.minimo_centavos'),
            ]),
            'ronda' => $ronda ? [
                'id' => $ronda->id, 'numero' => $ronda->numero, 'estado' => $ronda->estado,
                'cierra_en' => $ronda->cierra_en->toIso8601String(), 'color_ganador' => $ronda->color_ganador,
                'apuestas' => $ronda->apuestas->map(fn ($apuesta) => [
                    'id' => $apuesta->id, 'jugador_id' => $apuesta->jugador_id, 'nombre' => $apuesta->jugador->nombre,
                    'color' => $apuesta->color, 'monto_centavos' => $apuesta->monto_centavos,
                    'premio_centavos' => $apuesta->premio_centavos,
                ]),
            ] : null,
            'historial' => $sala->rondas()->where('estado', 'resuelta')->latest('numero')->limit(8)->get(['numero', 'color_ganador']),
        ])->header('Cache-Control', 'no-store');
    }

    public function listo(Request $request, Sala $sala): JsonResponse
    {
        $request->validate(['listo' => ['required', 'boolean']]);
        $jugador = $this->participante($sala);
        DB::transaction(function () use ($request, $sala, $jugador) {
            Sala::whereKey($sala->id)->lockForUpdate()->firstOrFail();
            abort_unless($jugador->fresh()->activo, 403, 'Debes volver a entrar.');
            if ($sala->rondas()->where('estado', 'apostando')->exists()) {
                throw ValidationException::withMessages(['sala' => 'Espera a que termine la ronda.']);
            }
            if ($request->boolean('listo') && $jugador->saldo_centavos < config('ruleta.minimo_centavos')) {
                throw ValidationException::withMessages(['saldo' => 'No tienes saldo suficiente para participar.']);
            }
            $jugador->update(['listo' => $request->boolean('listo'), 'ultima_conexion' => now()]);
        });
        SalaActualizada::notificar($sala->codigo);

        return response()->json(['mensaje' => 'Estado actualizado.']);
    }

    public function volver(Sala $sala): JsonResponse
    {
        $this->presencia->reincorporar($sala, $this->participante($sala));

        return response()->json(['mensaje' => 'Volviste a la sala con tu saldo anterior.']);
    }

    public function salir(Sala $sala): JsonResponse
    {
        $this->presencia->retirar($sala, $this->participante($sala));

        return response()->json(['mensaje' => 'Saliste de la sala. Tu saldo y apuestas se conservan.']);
    }

    public function quitar(Sala $sala, Jugador $jugador): JsonResponse
    {
        $this->presencia->retirar($sala, $jugador, $this->participante($sala));

        return response()->json(['mensaje' => 'Jugador retirado. Sus apuestas confirmadas conservan su resultado.']);
    }

    // La identidad sale del token (claim "sub"), nunca de datos enviados por el cliente.
    private function participante(Sala $sala): Jugador
    {
        $jugador = $sala->jugadores()->where('user_id', auth('api')->id())->first();
        abort_unless($jugador, 403, 'No perteneces a esta sala. Únete con el código desde la página principal.');

        return $jugador;
    }

    private function saldoInicial(Request $request): int
    {
        $datos = $request->validate(
            ['monto' => ['required', 'regex:/^\d{1,7}(\.\d{1,2})?$/']],
            ['monto.required' => 'Ingresa tu saldo inicial.', 'monto.regex' => 'Ingresa un monto con hasta dos decimales, usando punto.']
        );
        $partes = explode('.', $datos['monto']);
        $centavos = (int) $partes[0] * 100 + (int) str_pad($partes[1] ?? '', 2, '0');
        if ($centavos < config('ruleta.minimo_centavos') || $centavos > config('ruleta.saldo_maximo_centavos')) {
            throw ValidationException::withMessages(['monto' => 'El saldo inicial debe estar entre $5 y $1.000.000.']);
        }

        return $centavos;
    }
}
