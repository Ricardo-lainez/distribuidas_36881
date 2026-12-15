<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Jugador extends Model
{
    protected $table = 'jugadores';

    protected $fillable = ['sala_id', 'user_id', 'nombre', 'saldo_centavos', 'listo', 'ultima_conexion', 'activo', 'expulsado', 'pases_venganza'];

    protected function casts(): array
    {
        return ['saldo_centavos' => 'integer', 'listo' => 'boolean', 'ultima_conexion' => 'datetime', 'activo' => 'boolean', 'expulsado' => 'boolean', 'pases_venganza' => 'integer'];
    }
}
