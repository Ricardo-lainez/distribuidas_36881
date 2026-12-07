<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sala extends Model
{
    protected $fillable = ['codigo', 'administrador_id', 'capacidad', 'duracion_segundos', 'publica'];

    protected function casts(): array
    {
        return ['publica' => 'boolean'];
    }

    public function jugadores(): HasMany
    {
        return $this->hasMany(Jugador::class);
    }

    public function rondas(): HasMany
    {
        return $this->hasMany(Ronda::class);
    }
}
