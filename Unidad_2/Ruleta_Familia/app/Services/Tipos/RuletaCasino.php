<?php

namespace App\Services\Tipos;

use App\Models\Jugador;
use App\Models\Ronda;
use Illuminate\Support\Collection;

/**
 * Ruleta casino: 10 colores normales más plateado (cobra y paga ×2) y dorado (×3).
 * Varias apuestas por jugador, un dueño por color, premio = cargo × multiplicador.
 */
class RuletaCasino extends TipoRuleta
{
    public function clave(): string
    {
        return 'casino';
    }

    public function nombre(): string
    {
        return 'Ruleta casino';
    }

    public function usaDinero(): bool
    {
        return true;
    }

    public function coloresPorJugador(): ?int
    {
        return null;
    }

    public function colores(): array
    {
        $factores = config('ruleta.factores');

        return array_map(fn ($color) => [...$color, 'texto' => null, 'factor' => $factores[$color['id']] ?? 1],
            [...config('ruleta.colores'), config('ruleta.plateado'), config('ruleta.dorado')]);
    }

    // Plateado descuenta el doble y dorado el triple de la apuesta elegida.
    public function cargo(string $color, int $centavos): int
    {
        return $centavos * ($this->color($color)['factor'] ?? 1);
    }

    public function liquidar(Ronda $ronda, string $ganador, Collection $acertadas): array
    {
        $apuesta = $acertadas->first();
        if (! $apuesta) {
            return ['ganador' => null, 'premio_centavos' => 0];
        }
        // El cargo ya incluye el factor, así el premio también sale doble o triple.
        $premio = $apuesta->monto_centavos * config('ruleta.multiplicador');
        Jugador::whereKey($apuesta->jugador_id)->lockForUpdate()->firstOrFail()->increment('saldo_centavos', $premio);
        $apuesta->update(['premio_centavos' => $premio]);

        return ['ganador' => $apuesta->jugador_id, 'premio_centavos' => $premio];
    }
}
