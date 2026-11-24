<?php

return [
    'minimo_centavos' => 500,
    'saldo_maximo_centavos' => 100_000_000,
    // Retorno total: incluye la apuesta original. Solo saldo simulado.
    'multiplicador' => 10,
    'conexion_segundos' => 25,
    'ws_port' => (int) env('REVERB_PUBLIC_PORT', 8080),
    'colores' => [
        ['id' => 'verde', 'nombre' => 'Verde', 'hex' => '#22c55e'],
        ['id' => 'rojo', 'nombre' => 'Rojo', 'hex' => '#ef4444'],
        ['id' => 'azul', 'nombre' => 'Azul', 'hex' => '#3b82f6'],
        ['id' => 'amarillo', 'nombre' => 'Amarillo', 'hex' => '#eab308'],
        ['id' => 'morado', 'nombre' => 'Morado', 'hex' => '#a855f7'],
        ['id' => 'naranja', 'nombre' => 'Naranja', 'hex' => '#f97316'],
        ['id' => 'rosa', 'nombre' => 'Rosa', 'hex' => '#ec4899'],
        ['id' => 'turquesa', 'nombre' => 'Turquesa', 'hex' => '#14b8a6'],
        ['id' => 'blanco', 'nombre' => 'Blanco', 'hex' => '#e2e8f0'],
        ['id' => 'gris', 'nombre' => 'Gris', 'hex' => '#64748b'],
    ],
];
