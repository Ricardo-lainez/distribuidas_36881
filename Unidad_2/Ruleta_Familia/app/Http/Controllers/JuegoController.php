<?php

namespace App\Http\Controllers;

use App\Models\Jugador;
use App\Models\Sala;
use App\Services\ApuestaService;
use App\Services\PenitenciaService;
use App\Services\PresenciaService;
use App\Services\RecargaService;
use App\Services\RondaService;
use App\Services\SalaService;
use Illuminate\Http\Request;

class JuegoController extends Controller
{
    // Laravel resuelve los servicios desde su contenedor (inversión de dependencias).
    public function __construct(
        private RondaService $rondas,
        private ApuestaService $apuestas,
        private PresenciaService $presencia,
        private PenitenciaService $penitencias,
        private SalaService $salas,
        private RecargaService $recargas,
    ) {}

    public function iniciar(Request $request, Sala $sala)
    {
        $this->rondas->iniciar($sala, $this->jugador($request, $sala));

        return response()->json(['mensaje' => 'Comenzó el tiempo de apuestas.']);
    }

    public function apostar(Request $request, Sala $sala)
    {
        $jugador = $this->jugador($request, $sala);
        $conDinero = $sala->ruleta()->usaDinero();
        $datos = $request->validate([
            'ronda_id' => ['required', 'integer'],
            'color' => ['required', 'string', 'max:20'],
            // En premios y penitencias solo se elige el color.
            'monto' => [$conDinero ? 'required' : 'nullable', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
        ], ['monto.regex' => 'Ingresa una apuesta con hasta dos decimales, usando punto.']);
        $partes = explode('.', $datos['monto'] ?? '0');
        $centavos = $conDinero ? (int) $partes[0] * 100 + (int) str_pad($partes[1] ?? '', 2, '0') : 0;
        $this->apuestas->apostar($jugador, (int) $datos['ronda_id'], $datos['color'], $centavos);

        return response()->json(['mensaje' => $conDinero ? 'Apuesta confirmada. Tu color quedó reservado.' : 'Elegiste tu color. ¡Suerte!']);
    }

    public function venganza(Request $request, Sala $sala)
    {
        $datos = $request->validate([
            'accion' => ['required', 'in:'.PenitenciaService::COBRAR.','.PenitenciaService::SALVAR],
            'jugador_id' => ['required', 'integer'],
            'penitencia' => ['nullable', 'integer', 'min:0'],
        ], ['accion.in' => 'Elige cobrar o salvar.']);
        $castigo = $this->penitencias->usarPase($this->jugador($request, $sala), $datos['accion'], (int) $datos['jugador_id'],
            isset($datos['penitencia']) ? (int) $datos['penitencia'] : null);

        return response()->json(['mensaje' => $datos['accion'] === PenitenciaService::SALVAR
            ? 'Salvaste a '.$castigo->jugador->nombre.' de su penitencia.'
            : 'Cobraste a '.$castigo->jugador->nombre.': '.$castigo->texto]);
    }

    public function cumplir(Request $request, Sala $sala, int $castigo)
    {
        $this->penitencias->cumplir($this->jugador($request, $sala), $castigo);

        return response()->json(['mensaje' => 'Penitencia cumplida.']);
    }

    private function jugador(Request $request, Sala $sala, bool $requiereActivo = true): Jugador
    {
        $this->presencia->limpiarSala($sala);

        // Identidad criptográfica: el usuario sale del JWT verificado por el guard "api".
        return $this->salas->participante($sala, auth('api')->id(), $requiereActivo);
    }

    public function cancelar(Request $request, Sala $sala, int $apuesta)
    {
        $this->apuestas->cancelar($this->jugador($request, $sala), $apuesta);

        return response()->json(['mensaje' => 'Rollback completado: apuesta cancelada y saldo devuelto.']);
    }

    public function recargar(Request $request, Sala $sala)
    {
        $datos = $request->validate(['monto' => ['required', 'regex:/^\d{1,7}(\.\d{1,2})?$/']]);
        $partes = explode('.', $datos['monto']);
        $centavos = (int) $partes[0] * 100 + (int) str_pad($partes[1] ?? '', 2, '0');
        $recarga = $this->recargas->solicitar($this->jugador($request, $sala, false), $centavos);

        return response()->json(['mensaje' => $recarga->estado === 'aprobada'
            ? 'Saldo simulado recargado.' : 'Solicitud enviada. El administrador debe aprobar tu recarga.']);
    }

    public function responderRecarga(Request $request, Sala $sala, int $recarga)
    {
        $datos = $request->validate(['aprobar' => ['required', 'boolean']]);
        $resultado = $this->recargas->responder($this->jugador($request, $sala), $recarga, $request->boolean('aprobar'));

        return response()->json(['mensaje' => $datos['aprobar'] ? 'Recarga de '.$resultado->jugador->nombre.' aprobada.' : 'Recarga de '.$resultado->jugador->nombre.' denegada.']);
    }
}
