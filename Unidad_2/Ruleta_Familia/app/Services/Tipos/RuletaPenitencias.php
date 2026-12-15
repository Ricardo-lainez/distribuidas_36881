<?php

namespace App\Services\Tipos;

use App\Models\Castigo;
use App\Models\Jugador;
use App\Models\Ronda;
use Illuminate\Support\Collection;

/**
 * Ruleta de penitencias: de 4 a 12 colores; el último siempre es el dorado (pase de venganza).
 * Hasta 3 personas por color. Quien cae en un color normal recibe su penitencia;
 * quien cae en dorado gana un pase para cobrar una penitencia a alguien o salvar a alguien.
 */
class RuletaPenitencias extends TipoRuleta
{
    public const MIN_COLORES = 4;

    public const MAX_COLORES = 12;

    public const PASE = 'Pase de venganza';

    public function clave(): string
    {
        return 'penitencias';
    }

    public function nombre(): string
    {
        return 'Ruleta de penitencias';
    }

    public function maxPorColor(): int
    {
        return config('ruleta.max_por_color_penitencias');
    }

    public function colores(): array
    {
        $textos = array_values($this->sala->textos ?? []);
        $normales = array_map(fn ($color, $texto) => [...$color, 'texto' => $texto, 'factor' => 1],
            array_slice(self::paleta(), 0, count($textos)), $textos);

        return [...$normales, [...config('ruleta.dorado'), 'texto' => self::PASE, 'factor' => 1]];
    }

    // Penitencias que se pueden cobrar con un pase (todas menos el dorado).
    public function penitencias(): array
    {
        return array_values($this->sala->textos ?? []);
    }

    public function liquidar(Ronda $ronda, string $ganador, Collection $acertadas): array
    {
        $ids = $acertadas->pluck('jugador_id')->all();
        if ($ganador === 'dorado') {
            Jugador::whereIn('id', $ids)->lockForUpdate()->get()->each->increment('pases_venganza');

            return ['pases_para' => $ids];
        }
        $texto = $this->color($ganador)['texto'];
        foreach ($ids as $id) {
            Castigo::create(['sala_id' => $ronda->sala_id, 'ronda_id' => $ronda->id, 'jugador_id' => $id, 'texto' => $texto]);
        }

        return ['penitencia' => $texto, 'castigados' => $ids];
    }
}
