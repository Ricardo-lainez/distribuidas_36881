<?php

namespace App\Http\Controllers;

use App\Models\Jugador;
use App\Models\Sala;
use App\Services\ApuestaService;
use App\Services\PresenciaService;
use App\Services\RondaService;
use Illuminate\Http\Request;

class JuegoController extends Controller
{
    // Laravel resuelve los servicios desde su contenedor (inversión de dependencias).
    public function __construct(
        private RondaService $rondas,
        private ApuestaService $apuestas,
        private PresenciaService $presencia,
    ) {}

    public function iniciar(Request $request, Sala $sala)
    {
        $this->rondas->iniciar($sala, $this->jugador($request, $sala));

        return response()->json(['mensaje' => 'Comenzó el tiempo de apuestas.']);
    }

    public function apostar(Request $request, Sala $sala)
    {
        $jugador = $this->jugador($request, $sala);
        $datos = $request->validate([
            'ronda_id' => ['required', 'integer'],
            'color' => ['required', 'string', 'max:20'],
            'monto' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
        ], ['monto.regex' => 'Ingresa una apuesta con hasta dos decimales, usando punto.']);
        $partes = explode('.', $datos['monto']);
        $centavos = (int) $partes[0] * 100 + (int) str_pad($partes[1] ?? '', 2, '0');
        $this->apuestas->apostar($jugador, (int) $datos['ronda_id'], $datos['color'], $centavos);

        return response()->json(['mensaje' => 'Apuesta confirmada. Tu color quedó reservado.']);
    }

    private function jugador(Request $request, Sala $sala, bool $requiereActivo = true): Jugador
    {
        $this->presencia->limpiarSala($sala);
        // Identidad criptográfica: el usuario sale del JWT verificado por el guard "api".
        $jugador = $sala->jugadores()->where('user_id', auth('api')->id())->first();
        abort_unless($jugador, 403, 'No perteneces a esta sala.');
        if ($requiereActivo) {
            abort_unless($jugador->activo && ! $jugador->expulsado, 403, 'Debes volver a entrar a esta sala.');
        }

        return $jugador;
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
        $this->apuestas->recargar($this->jugador($request, $sala, false), $centavos);

        return response()->json(['mensaje' => 'Saldo simulado recargado.']);
    }
}
