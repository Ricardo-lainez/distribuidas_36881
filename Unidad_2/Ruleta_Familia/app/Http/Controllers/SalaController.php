<?php

namespace App\Http\Controllers;

use App\Models\Jugador;
use App\Models\Recarga;
use App\Models\Sala;
use App\Models\SolicitudIngreso;
use App\Services\EliminacionService;
use App\Services\IngresoService;
use App\Services\PresenciaService;
use App\Services\SalaService;
use App\Services\Tipos\RuletaPenitencias;
use App\Services\Tipos\RuletaPremios;
use App\Services\Tipos\TipoRuleta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SalaController extends Controller
{
    // Laravel resuelve los servicios desde su contenedor (inversión de dependencias).
    // El controlador valida el formato de la petición y responde; las reglas viven en los servicios.
    public function __construct(
        private SalaService $salas,
        private PresenciaService $presencia,
        private IngresoService $ingresos,
        private EliminacionService $eliminacion,
    ) {}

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
            ->latest('updated_at')->limit(12)->get()
            ->map(fn (Sala $sala) => [...$sala->only(['codigo', 'publica', 'capacidad']), 'propia' => $sala->esDe(auth('api')->id())]);

        return response()->json(['salas' => $salas]);
    }

    public function crear(Request $request): JsonResponse
    {
        $opciones = $request->validate([
            'tipo' => ['sometimes', Rule::in(TipoRuleta::TIPOS)],
            'capacidad' => ['required', 'integer', 'between:2,'.config('ruleta.capacidad_maxima')],
            'duracion_segundos' => ['required', 'integer', 'in:15,30,45,60'],
            'publica' => ['sometimes', 'boolean'],
            // Casino: true = todos empiezan con el saldo del creador; false = cada quien pone el suyo.
            'saldo_igual' => ['sometimes', 'boolean'],
        ], ['tipo.in' => 'Elige un tipo de ruleta válido.']);
        $opciones['textos'] = $this->textos($request, $opciones['tipo'] ?? 'casino');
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
        $resultado = $this->salas->unirse(auth('api')->user(), $destino, $this->centavos($request));

        // 202: solicitud recibida, falta que el dueño la apruebe.
        return response()->json(
            ['codigo' => $destino->codigo, 'url' => route('sala', $destino->codigo), 'resultado' => $resultado],
            [SalaService::NUEVO => 201, SalaService::REINGRESO => 200, SalaService::PENDIENTE => 202][$resultado],
        );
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
        // Quien espera la aprobación de una sala privada solo ve el estado de su solicitud.
        $propia = SolicitudIngreso::where('sala_id', $sala->id)->where('user_id', auth('api')->id())->where('estado', '!=', 'aprobada')->first();
        if ($propia) {
            return response()->json(['solicitud' => $propia->estado, 'hay_administrador' => $sala->administrador_id !== null])->header('Cache-Control', 'no-store');
        }
        $jugador = $this->participante($sala);
        $this->presencia->latido($jugador);
        $ronda = $sala->rondas()->latest('numero')->with('apuestas.jugador')->first();
        $jugadores = $sala->jugadores()->where('activo', true)->orderBy('id')->get();
        $tipo = $sala->ruleta();
        $esAdmin = $sala->administrador_id === $jugador->id;
        $recargas = Recarga::where('sala_id', $sala->id)->with('jugador:id,nombre')->latest('id');
        $solicitudes = $this->ingresos->puedeAutorizar($sala, $jugador)
            ? SolicitudIngreso::where('sala_id', $sala->id)->where('estado', 'pendiente')->with('usuario:id,name')->oldest('updated_at')->get() : collect();
        $castigos = $sala->castigos()->with(['jugador:id,nombre', 'aplicadoPor:id,nombre', 'ronda:id,numero'])->latest('id')->limit(20)->get();

        return response()->json([
            'servidor_ahora' => now()->toIso8601String(),
            'sala' => [
                'codigo' => $sala->codigo, 'capacidad' => $sala->capacidad, 'duracion' => $sala->duracion_segundos, 'publica' => $sala->publica,
                'tipo' => $tipo->clave(), 'tipo_nombre' => $tipo->nombre(), 'usa_dinero' => $tipo->usaDinero(),
                'max_por_color' => $tipo->maxPorColor(), 'colores_por_jugador' => $tipo->coloresPorJugador(),
                'colores' => $tipo->colores(),
                'saldo_igual' => $sala->saldo_inicial_centavos !== null, 'saldo_inicial_centavos' => $sala->saldo_inicial_centavos,
            ],
            'yo' => ['id' => $jugador->id, 'nombre' => $jugador->nombre, 'saldo_centavos' => $jugador->saldo_centavos, 'listo' => $jugador->listo, 'administrador' => $sala->administrador_id === $jugador->id, 'propietario' => $sala->esDe($jugador->user_id), 'activo' => $jugador->activo, 'expulsado' => $jugador->expulsado, 'pases_venganza' => $jugador->pases_venganza],
            'jugadores' => $jugadores->map(fn ($item) => [
                'id' => $item->id, 'nombre' => $item->nombre, 'listo' => $item->listo,
                'conectado' => $item->ultima_conexion->gte(now()->subSeconds(config('ruleta.conexion_segundos'))),
                'administrador' => $item->id === $sala->administrador_id,
                'puede_apostar' => ! $tipo->usaDinero() || $item->saldo_centavos >= config('ruleta.minimo_centavos'),
                'pases_venganza' => $item->pases_venganza,
            ]),
            'ronda' => $ronda ? [
                'id' => $ronda->id, 'numero' => $ronda->numero, 'estado' => $ronda->estado,
                'cierra_en' => $ronda->cierra_en->toIso8601String(), 'color_ganador' => $ronda->color_ganador,
                'resultado_texto' => $ronda->resultado_texto,
                'apuestas' => $ronda->apuestas->map(fn ($apuesta) => [
                    'id' => $apuesta->id, 'jugador_id' => $apuesta->jugador_id, 'nombre' => $apuesta->jugador->nombre,
                    'color' => $apuesta->color, 'monto_centavos' => $apuesta->monto_centavos,
                    'premio_centavos' => $apuesta->premio_centavos,
                ]),
            ] : null,
            'historial' => $sala->rondas()->where('estado', 'resuelta')->latest('numero')->limit(8)->get(['numero', 'color_ganador', 'resultado_texto']),
            // Recargas: el administrador ve las pendientes; cada jugador, su última solicitud.
            'recargas' => $esAdmin ? (clone $recargas)->where('estado', 'pendiente')->get()->map(fn ($r) => [
                'id' => $r->id, 'jugador_id' => $r->jugador_id, 'nombre' => $r->jugador->nombre, 'centavos' => $r->centavos,
            ]) : [],
            'mi_recarga' => (clone $recargas)->where('jugador_id', $jugador->id)->first()?->only(['id', 'centavos', 'estado']),
            'solicitudes' => $solicitudes->map(fn ($s) => ['id' => $s->id, 'nombre' => $s->usuario->name, 'centavos' => $s->saldo_centavos]),
            'castigos' => $castigos->map(fn ($castigo) => [
                'id' => $castigo->id, 'jugador_id' => $castigo->jugador_id, 'nombre' => $castigo->jugador->nombre,
                'texto' => $castigo->texto, 'origen' => $castigo->origen, 'estado' => $castigo->estado,
                'ronda' => $castigo->ronda?->numero, 'aplicado_por' => $castigo->aplicadoPor?->nombre,
            ]),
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

        return response()->json(['mensaje' => $sala->ruleta()->usaDinero() ? 'Volviste a la sala con tu saldo anterior.' : 'Volviste a la sala.']);
    }

    public function salir(Sala $sala): JsonResponse
    {
        $this->presencia->retirar($sala, $this->participante($sala));

        return response()->json(['mensaje' => $sala->ruleta()->usaDinero() ? 'Saliste de la sala. Tu saldo y apuestas se conservan.' : 'Saliste de la sala.']);
    }

    public function quitar(Sala $sala, Jugador $jugador): JsonResponse
    {
        $this->presencia->retirar($sala, $jugador, $this->participante($sala));

        return response()->json(['mensaje' => 'Jugador retirado. Sus apuestas confirmadas conservan su resultado.']);
    }

    // Salas privadas: el dueño o el administrador acepta o rechaza a quien pidió entrar.
    public function responderSolicitud(Request $request, Sala $sala, int $solicitud): JsonResponse
    {
        $request->validate(['aprobar' => ['required', 'boolean']]);
        $aprobar = $request->boolean('aprobar');
        $this->presencia->limpiarSala($sala);
        $respuesta = $this->ingresos->responder($sala, $this->participante($sala), $solicitud, $aprobar);

        return response()->json(['mensaje' => $respuesta->usuario->name.($aprobar ? ' ya puede jugar.' : ' no fue aceptado.')]);
    }

    public function cancelarSolicitud(Sala $sala): JsonResponse
    {
        $this->ingresos->cancelar($sala, auth('api')->user());

        return response()->json(['mensaje' => 'Cancelaste tu solicitud.']);
    }

    // Borrado definitivo; solo quien creó la sala.
    public function eliminar(Sala $sala): JsonResponse
    {
        $this->eliminacion->eliminarPorDueno($sala, auth('api')->user());

        return response()->json(['mensaje' => 'Sala '.$sala->codigo.' eliminada.']);
    }

    // El administrador cambia premios o penitencias entre rondas.
    public function configurar(Request $request, Sala $sala): JsonResponse
    {
        $jugador = $this->participante($sala);
        $textos = $this->textos($request, $sala->tipo);
        $this->salas->configurar($sala, $jugador, $textos);

        return response()->json(['mensaje' => 'Ruleta actualizada.']);
    }

    // Premios (4 a 10) o penitencias (3 a 11 más el dorado), uno por color. Casino no lleva textos.
    private function textos(Request $request, string $tipo): ?array
    {
        if ($tipo === 'casino') {
            return null;
        }
        if (is_array($request->input('textos'))) {
            $request->merge(['textos' => array_map(fn ($t) => is_string($t) ? trim($t) : $t, $request->input('textos'))]);
        }
        [$min, $max, $largo, $nombre] = $tipo === 'premios'
            ? [RuletaPremios::MIN_COLORES, RuletaPremios::MAX_COLORES, 60, 'premios']
            : [RuletaPenitencias::MIN_COLORES - 1, RuletaPenitencias::MAX_COLORES - 1, 80, 'penitencias'];
        $datos = $request->validate([
            'textos' => ['required', 'array', "between:$min,$max"],
            'textos.*' => ['required', 'string', "max:$largo"],
        ], [
            'textos.required' => "Escribe los $nombre de la ruleta.",
            'textos.between' => $tipo === 'premios'
                ? 'La ruleta de premios lleva de 4 a 10 colores, un premio por color.'
                : 'La ruleta de penitencias lleva de 4 a 12 colores: hasta 11 penitencias más el dorado.',
            'textos.*.required' => 'Completa el texto de cada color.',
            'textos.*.max' => "Cada texto puede tener hasta $largo caracteres.",
        ]);

        return array_values($datos['textos']);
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
