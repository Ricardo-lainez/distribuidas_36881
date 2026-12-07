<?php

namespace App\Http\Controllers;

use App\Events\SalaActualizada;
use App\Models\Jugador;
use App\Models\Sala;
use App\Services\RondaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SalaController extends Controller
{
    public function inicio(Request $request)
    {
        $jugador = Jugador::find($request->session()->get('jugador_id'));
        if ($jugador) {
            $request->session()->put('jugadores_salas.'.$jugador->sala_id, $jugador->id);
        }

        $ids = array_keys($request->session()->get('jugadores_salas', []));
        if ($jugador) {
            $ids[] = $jugador->sala_id;
        }
        $publicas = Sala::where('publica', true)->whereDoesntHave('rondas', fn ($q) => $q->where('estado', 'apostando'))
            ->withCount(['jugadores as presentes' => fn ($q) => $q->where('activo', true)])->latest()->limit(50)->get()
            ->filter(fn ($sala) => $sala->presentes < $sala->capacidad);

        return response()->view('inicio', [
            'salaActual' => $jugador ? Sala::find($jugador->sala_id) : null,
            'publicas' => $publicas,
            'recientes' => Sala::whereIn('id', $ids)->latest('updated_at')->limit(12)->get(),
        ])->header('Cache-Control', 'no-store');
    }

    public function crear(Request $request)
    {
        $datos = $this->datosIngreso($request);
        $opciones = $request->validate([
            'capacidad' => ['required', 'integer', 'between:2,10'],
            'duracion_segundos' => ['required', 'integer', 'in:15,30,45,60'],
            'publica' => ['sometimes', 'boolean'],
        ]);
        [$sala, $jugador] = DB::transaction(function () use ($datos, $opciones) {
            do {
                $codigo = Str::upper(Str::random(6));
            } while (Sala::where('codigo', $codigo)->exists());
            $sala = Sala::create(['codigo' => $codigo, ...$opciones]);
            $jugador = $sala->jugadores()->create([...$datos, 'ultima_conexion' => now()]);
            $sala->update(['administrador_id' => $jugador->id]);

            return [$sala, $jugador];
        });
        $request->session()->regenerate();
        $request->session()->put('jugador_id', $jugador->id);
        $request->session()->put('jugadores_salas.'.$sala->id, $jugador->id);

        return redirect()->route('sala', $sala->codigo);
    }

    public function unirse(Request $request)
    {
        if (is_string($request->input('codigo'))) {
            $request->merge(['codigo' => Str::upper(trim($request->input('codigo')))]);
        }
        $request->validate(['codigo' => ['required', 'alpha_num:ascii', 'size:6']]);
        $destino = Sala::where('codigo', $request->input('codigo'))->first();
        if ($destino) {
            (new RondaService)->limpiarSala($destino);
            $id = $request->session()->get('jugadores_salas.'.$destino->id, $request->session()->get('jugador_id'));
            $anterior = Jugador::whereKey($id)->where('sala_id', $destino->id)->first();
            if ($anterior) {
                (new RondaService)->reincorporar($destino, $anterior);
                $request->session()->put('jugador_id', $anterior->id);
                $request->session()->put('jugadores_salas.'.$destino->id, $anterior->id);

                return redirect()->route('sala', $destino->codigo);
            }
        }
        $datos = $this->datosIngreso($request);
        [$sala, $jugador] = DB::transaction(function () use ($request, $datos) {
            $sala = Sala::where('codigo', $request->input('codigo'))->lockForUpdate()->first();
            if (! $sala) {
                throw ValidationException::withMessages(['codigo' => 'No existe una sala con ese código.']);
            }
            if ($sala->jugadores()->where('activo', true)->count() >= $sala->capacidad) {
                throw ValidationException::withMessages(['codigo' => 'La sala está completa.']);
            }
            if ($sala->jugadores()->whereRaw('LOWER(nombre) = ?', [mb_strtolower($datos['nombre'])])->exists()) {
                throw ValidationException::withMessages(['nombre' => 'Ese nombre ya está en uso en la sala.']);
            }

            $jugador = $sala->jugadores()->create([...$datos, 'ultima_conexion' => now()]);
            if (! $sala->administrador_id) {
                $sala->update(['administrador_id' => $jugador->id]);
            }

            return [$sala, $jugador];
        });
        $request->session()->regenerate();
        $request->session()->put('jugador_id', $jugador->id);
        $request->session()->put('jugadores_salas.'.$sala->id, $jugador->id);
        SalaActualizada::notificar($sala->codigo);

        return redirect()->route('sala', $sala->codigo);
    }

    public function mostrar(Request $request, Sala $sala)
    {
        $this->participante($request, $sala);

        return response()->view('sala', ['sala' => $sala])->header('Cache-Control', 'no-store');
    }

    public function estado(Request $request, Sala $sala)
    {
        (new RondaService)->limpiarSala($sala);
        $sala->refresh();
        $jugador = $this->participante($request, $sala);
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

    public function listo(Request $request, Sala $sala)
    {
        $request->validate(['listo' => ['required', 'boolean']]);
        $jugador = $this->participante($request, $sala);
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

    private function participante(Request $request, Sala $sala): Jugador
    {
        $id = $request->session()->get('jugadores_salas.'.$sala->id, $request->session()->get('jugador_id'));
        $jugador = Jugador::find($id);
        abort_unless($jugador && $jugador->sala_id === $sala->id, 403, 'Ingresa a la sala desde la bienvenida y conserva tu sesión.');

        return $jugador;
    }

    public function volver(Request $request, Sala $sala)
    {
        (new RondaService)->reincorporar($sala, $this->participante($request, $sala));

        return response()->json(['mensaje' => 'Volviste a la sala con tu saldo anterior.']);
    }

    public function salir(Request $request, Sala $sala)
    {
        (new RondaService)->retirar($sala, $this->participante($request, $sala));

        return response()->json(['mensaje' => 'Saliste de la sala. Tu saldo y apuestas se conservan.']);
    }

    public function quitar(Request $request, Sala $sala, Jugador $jugador)
    {
        (new RondaService)->retirar($sala, $jugador, $this->participante($request, $sala));

        return response()->json(['mensaje' => 'Jugador retirado. Sus apuestas confirmadas conservan su resultado.']);
    }

    private function datosIngreso(Request $request): array
    {
        if (is_string($request->input('nombre'))) {
            $request->merge(['nombre' => trim($request->input('nombre'))]);
        }
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'min:2', 'max:30'],
            'monto' => ['required', 'regex:/^\d{1,7}(\.\d{1,2})?$/'],
        ], ['nombre.required' => 'Ingresa tu nombre.', 'monto.regex' => 'Ingresa un monto con hasta dos decimales, usando punto.']);
        $partes = explode('.', $datos['monto']);
        $centavos = (int) $partes[0] * 100 + (int) str_pad($partes[1] ?? '', 2, '0');
        if ($centavos < config('ruleta.minimo_centavos') || $centavos > config('ruleta.saldo_maximo_centavos')) {
            throw ValidationException::withMessages(['monto' => 'El saldo inicial debe estar entre $5 y $1.000.000.']);
        }

        return ['nombre' => $datos['nombre'], 'saldo_centavos' => $centavos];
    }
}
