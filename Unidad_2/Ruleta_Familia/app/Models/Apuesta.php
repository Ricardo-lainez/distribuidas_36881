<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Apuesta extends Model
{
    protected $fillable = ['ronda_id', 'jugador_id', 'color', 'monto_centavos', 'premio_centavos', 'cupo'];

    protected function casts(): array
    {
        return ['monto_centavos' => 'integer', 'premio_centavos' => 'integer'];
    }

    public function jugador(): BelongsTo
    {
        return $this->belongsTo(Jugador::class);
    }
}
