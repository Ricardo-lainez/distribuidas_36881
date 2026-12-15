<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Penitencia asignada a un jugador, por la ruleta o por un pase de venganza.
class Castigo extends Model
{
    protected $fillable = ['sala_id', 'ronda_id', 'jugador_id', 'texto', 'origen', 'estado', 'aplicado_por_id'];

    public function jugador(): BelongsTo
    {
        return $this->belongsTo(Jugador::class);
    }

    public function aplicadoPor(): BelongsTo
    {
        return $this->belongsTo(Jugador::class, 'aplicado_por_id');
    }

    public function ronda(): BelongsTo
    {
        return $this->belongsTo(Ronda::class);
    }
}
