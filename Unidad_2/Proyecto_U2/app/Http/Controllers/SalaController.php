<?php

namespace App\Http\Controllers;

use App\Models\Jugador;
use App\Models\Sala;
use App\Services\PresenciaService;
use App\Services\SalaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SalaController extends Controller
{
    // Laravel resuelve los servicios desde su contenedor (inversión de dependencias).
    // El controlador valida el formato de la petición y responde; las reglas viven en los servicios.
    public function __construct(private SalaService $salas, private PresenciaService $presencia) {}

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
        $opciones = $request->validate([
            'capacidad' => ['required', 'integer', 'between:2,10'],
            'duracion_segundos' => ['required', 'integer', 'in:15,30,45,60'],
            'publica' => ['sometimes', 'boolean'],
        ]);
        $sala = $this->salas->crear(auth('api')->user(), $opciones, $this->centavos($request));

        return response()->json(['codigo' => $sala->codigo, 'url' => route('sala', $sala->codigo)], 201);
    }

    public function unirse(Request $request): JsonResponse
    {
        if (is_string($request->input('codigo'))) {
            $request->merge(['codigo' => Str::upper(trim($request->input('codigo')))]);
        }
        $request->validate(['codigo' => ['required', 'alpha_num:ascii', 'size:6']]);
        $destino = $this->salas->buscar($request->input('codigo'));
        $nuevo = $this->salas->unirse(auth('api')->user(), $destino, $this->centavos($request));

        return response()->json(['codigo' => $destino->codigo, 'url' => route('sala', $destino->codigo)], $nuevo ? 201 : 200);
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
        $this->presencia->latido($jugador);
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
        $this->salas->marcarListo($sala, $jugador, $request->boolean('listo'));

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
        return $this->salas->participante($sala, auth('api')->id());
    }

    // Solo convierte el texto del monto a centavos; si hace falta y su rango lo decide SalaService.
    private function centavos(Request $request): ?int
    {
        if (blank($request->input('monto'))) {
            return null;
        }
        $datos = $request->validate(
            ['monto' => ['regex:/^\d{1,7}(\.\d{1,2})?$/']],
            ['monto.regex' => 'Ingresa un monto con hasta dos decimales, usando punto.']
        );
        $partes = explode('.', $datos['monto']);

        return (int) $partes[0] * 100 + (int) str_pad($partes[1] ?? '', 2, '0');
    }
}
