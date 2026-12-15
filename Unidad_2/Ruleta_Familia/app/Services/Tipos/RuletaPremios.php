<?php

namespace App\Services\Tipos;

use App\Models\Ronda;
use Illuminate\Support\Collection;

/**
 * Ruleta de premios: de 4 a 10 colores, cada uno con un premio escrito por el creador.
 * Cada jugador elige un solo color y cada color tiene un solo dueño: hay como máximo un ganador.
 */
class RuletaPremios extends TipoRuleta
{
    public const MIN_COLORES = 4;

    public const MAX_COLORES = 10;

    public function clave(): string
    {
        return 'premios';
    }

    public function nombre(): string
    {
        return 'Ruleta de premios';
    }

    public function colores(): array
    {
        $textos = array_values($this->sala->textos ?? []);

        return array_map(fn ($color, $texto) => [...$color, 'texto' => $texto, 'factor' => 1],
            array_slice(config('ruleta.colores'), 0, count($textos)), $textos);
    }

    public function liquidar(Ronda $ronda, string $ganador, Collection $acertadas): array
    {
        return ['ganador' => $acertadas->first()?->jugador_id, 'premio' => $this->color($ganador)['texto']];
    }
}
