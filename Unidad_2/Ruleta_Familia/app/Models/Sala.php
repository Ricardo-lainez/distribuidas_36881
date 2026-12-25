<?php

namespace App\Models;

use App\Services\Tipos\TipoRuleta;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sala extends Model
{
    protected $fillable = ['codigo', 'administrador_id', 'propietario_id', 'capacidad', 'duracion_segundos', 'publica', 'tipo', 'textos', 'saldo_inicial_centavos'];

    protected function casts(): array
    {
        return ['publica' => 'boolean', 'textos' => 'array', 'saldo_inicial_centavos' => 'integer'];
    }

    public function jugadores(): HasMany
    {
        return $this->hasMany(Jugador::class);
    }

    public function castigos(): HasMany
    {
        return $this->hasMany(Castigo::class);
    }

    // Dueño: quien creó la sala. No cambia aunque el rol de administrador pase a otro jugador.
    public function esDe(?int $userId): bool
    {
        return $userId !== null && $this->propietario_id === $userId;
    }

    // Estrategia del tipo de ruleta (casino, premios o penitencias).
    public function ruleta(): TipoRuleta
    {
        return TipoRuleta::para($this);
    }

    public function rondas(): HasMany
    {
        return $this->hasMany(Ronda::class);
    }
}
