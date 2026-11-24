<?php

namespace App\Http\Controllers;

use App\Events\SalaActualizada;
use App\Models\Jugador;
use App\Models\Sala;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SalaController extends Controller
{
    public function inicio(Request $request)
    {
        $jugador = Jugador::find($request->session()->get('jugador_id'));

        return view('inicio', ['salaActual' => $jugador ? Sala::find($jugador->sala_id) : null]);
    }

    public function crear(Request $request)
    {
        $datos = $this->datosIngreso($request);
        $opciones = $request->validate([
            'capacidad' => ['required', 'integer', 'between:2,10'],
            'duracion_segundos' => ['required', 'integer', 'in:15,30,45,60'],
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

        return redirect()->route('sala', $sala->codigo);
    }

    public function unirse(Request $request)
    {
        $datos = $this->datosIngreso($request);
        if (is_string($request->input('codigo'))) {
            $request->merge(['codigo' => Str::upper(trim($request->input('codigo')))]);
        }
        $request->validate(['codigo' => ['required', 'alpha_num:ascii', 'size:6']]);
        [$sala, $jugador] = DB::transaction(function () use ($request, $datos) {
            $sala = Sala::where('codigo', $request->input('codigo'))->lockForUpdate()->first();
            if (! $sala) {
                throw ValidationException::withMessages(['codigo' => 'No existe una sala con ese código.']);
            }
            if ($sala->rondas()->exists()) {
                throw ValidationException::withMessages(['codigo' => 'La partida ya comenzó. Solo pueden volver los participantes con su sesión original.']);
            }
            if ($sala->jugadores()->count() >= $sala->capacidad) {
                throw ValidationException::withMessages(['codigo' => 'La sala está completa.']);
            }
            if ($sala->jugadores()->whereRaw('LOWER(nombre) = ?', [mb_strtolower($datos['nombre'])])->exists()) {
                throw ValidationException::withMessages(['nombre' => 'Ese nombre ya está en uso en la sala.']);
            }

            return [$sala, $sala->jugadores()->create([...$datos, 'ultima_conexion' => now()])];
        });
        $request->session()->regenerate();
        $request->session()->put('jugador_id', $jugador->id);
        SalaActualizada::notificar($sala->codigo);

        return redirect()->route('sala', $sala->codigo);
    }

    public function mostrar(Request $request, Sala $sala)
    {
        $this->participante($request, $sala);

        return view('sala', ['sala' => $sala]);
    }

    public function estado(Request $request, Sala $sala)
    {
        $jugador = $this->participante($request, $sala);
        $jugador->update(['ultima_conexion' => now()]);
        $ronda = $sala->rondas()->latest('numero')->with('apuestas.jugador')->first();
        $jugadores = $sala->jugadores()->orderBy('id')->get();

        return response()->json([
            'servidor_ahora' => now()->toIso8601String(),
            'sala' => ['codigo' => $sala->codigo, 'capacidad' => $sala->capacidad, 'duracion' => $sala->duracion_segundos],
            'yo' => ['id' => $jugador->id, 'nombre' => $jugador->nombre, 'saldo_centavos' => $jugador->saldo_centavos, 'listo' => $jugador->listo, 'administrador' => $sala->administrador_id === $jugador->id],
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
                    'jugador_id' => $apuesta->jugador_id, 'nombre' => $apuesta->jugador->nombre,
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
        $jugador = Jugador::find($request->session()->get('jugador_id'));
        abort_unless($jugador && $jugador->sala_id === $sala->id, 403, 'Ingresa a la sala desde la bienvenida y conserva tu sesión.');

        return $jugador;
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
