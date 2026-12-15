<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ronda extends Model
{
    protected $fillable = ['sala_id', 'numero', 'estado', 'cierra_en', 'color_ganador', 'resuelta_en', 'resultado_texto'];

    protected function casts(): array
    {
        return ['cierra_en' => 'datetime', 'resuelta_en' => 'datetime'];
    }

    public function apuestas(): HasMany
    {
        return $this->hasMany(Apuesta::class);
    }
}
