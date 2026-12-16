<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Recarga extends Model
{
    protected $fillable = ['sala_id', 'jugador_id', 'centavos', 'estado', 'resuelta_por_id'];

    protected function casts(): array
    {
        return ['centavos' => 'integer'];
    }

    public function jugador(): BelongsTo
    {
        return $this->belongsTo(Jugador::class);
    }
}
