<?php

namespace App\Services\Tipos;

use App\Models\Jugador;
use App\Models\Ronda;
use Illuminate\Support\Collection;

/**
 * Ruleta casino: 10 colores normales más plateado (cobra y paga ×2) y dorado (×3).
 * Hasta 3 colores por jugador y 2 personas por color. Quien acierta recupera lo
 * descontado y gana ese mismo valor: $10 a un color normal gana $10, al plateado
 * (descuenta $20) gana $20 y al dorado (descuenta $30) gana $30.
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

    public function maxPorColor(): int
    {
        return config('ruleta.max_por_color_casino');
    }

    public function coloresPorJugador(): ?int
    {
        return config('ruleta.colores_por_jugador_casino');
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
        // Cada acierto (pueden ser 2 personas) recupera lo descontado y gana el mismo valor.
        // El cargo ya incluye el factor: $10 al dorado descuenta $30 y gana $30.
        foreach ($acertadas as $apuesta) {
            $ganancia = $apuesta->monto_centavos;
            Jugador::whereKey($apuesta->jugador_id)->lockForUpdate()->firstOrFail()->increment('saldo_centavos', $apuesta->monto_centavos + $ganancia);
            $apuesta->update(['premio_centavos' => $ganancia]);
        }

        return ['ganadores' => $acertadas->pluck('jugador_id')->all(), 'premio_centavos' => (int) $acertadas->sum('premio_centavos')];
    }
}
