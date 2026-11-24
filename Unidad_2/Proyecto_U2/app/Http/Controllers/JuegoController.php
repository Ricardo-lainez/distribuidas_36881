<?php

namespace App\Http\Controllers;

use App\Models\Jugador;
use App\Models\Sala;
use App\Services\ApuestaService;
use App\Services\RondaService;
use Illuminate\Http\Request;

class JuegoController extends Controller
{
    public function iniciar(Request $request, Sala $sala)
    {
        (new RondaService)->iniciar($sala, $this->jugador($request, $sala));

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
        (new ApuestaService)->apostar($jugador, (int) $datos['ronda_id'], $datos['color'], $centavos);

        return response()->json(['mensaje' => 'Apuesta confirmada. Tu color quedó reservado.']);
    }

    private function jugador(Request $request, Sala $sala): Jugador
    {
        $jugador = Jugador::find($request->session()->get('jugador_id'));
        abort_unless($jugador && $jugador->sala_id === $sala->id, 403, 'No perteneces a esta sala.');

        return $jugador;
    }
}
