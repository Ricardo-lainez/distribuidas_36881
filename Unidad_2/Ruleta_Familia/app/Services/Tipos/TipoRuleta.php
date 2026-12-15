<?php

namespace App\Services\Tipos;

use App\Models\Apuesta;
use App\Models\Ronda;
use App\Models\Sala;
use Illuminate\Support\Collection;

/**
 * Estrategia (patrón Strategy) de cada tipo de ruleta.
 *
 * Abierto/cerrado: para agregar otro tipo se crea una subclase y se
 * registra en para(); los servicios de apuestas y rondas no cambian.
 */
abstract class TipoRuleta
{
    public const TIPOS = ['casino', 'premios', 'penitencias'];

    public function __construct(protected Sala $sala) {}

    public static function para(Sala $sala): self
    {
        return match ($sala->tipo ?? 'casino') {
            'premios' => new RuletaPremios($sala),
            'penitencias' => new RuletaPenitencias($sala),
            default => new RuletaCasino($sala),
        };
    }

    abstract public function clave(): string;

    abstract public function nombre(): string;

    /**
     * Colores de la rueda en orden: id, nombre, hex, texto (premio o penitencia) y factor.
     *
     * @return list<array{id: string, nombre: string, hex: string, texto: ?string, factor: int}>
     */
    abstract public function colores(): array;

    // El tipo maneja saldo simulado (solo casino).
    public function usaDinero(): bool
    {
        return false;
    }

    // Personas que pueden elegir el mismo color en una ronda.
    public function maxPorColor(): int
    {
        return 1;
    }

    // Colores que puede elegir un jugador por ronda; null = sin límite.
    public function coloresPorJugador(): ?int
    {
        return 1;
    }

    // Centavos que se descuentan al elegir ese color.
    public function cargo(string $color, int $centavos): int
    {
        return 0;
    }

    /**
     * Aplica el resultado dentro de la transacción de RondaService::resolver.
     *
     * @param  Collection<int, Apuesta>  $acertadas  apuestas al color ganador, ya bloqueadas
     * @return array<string, mixed> datos para el log
     */
    abstract public function liquidar(Ronda $ronda, string $ganador, Collection $acertadas): array;

    public function color(string $id): ?array
    {
        foreach ($this->colores() as $color) {
            if ($color['id'] === $id) {
                return $color;
            }
        }

        return null;
    }

    // Colores normales (sin dorado), útiles para premios y penitencias.
    protected static function paleta(): array
    {
        return [...config('ruleta.colores'), config('ruleta.plateado')];
    }
}
