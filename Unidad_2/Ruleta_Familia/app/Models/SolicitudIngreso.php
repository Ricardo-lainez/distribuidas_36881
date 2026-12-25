<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SolicitudIngreso extends Model
{
    protected $table = 'solicitudes_ingreso';

    protected $fillable = ['sala_id', 'user_id', 'saldo_centavos', 'estado'];

    protected function casts(): array
    {
        return ['saldo_centavos' => 'integer'];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
