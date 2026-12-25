<?php

return [
    'minimo_centavos' => 500,
    'saldo_maximo_centavos' => 100_000_000,
    // Retorno total: incluye la apuesta original. Solo saldo simulado.
    'conexion_segundos' => 25,
    // Una sala sin nadie conectado durante estas horas se elimina sola.
    'desuso_horas' => (int) env('RULETA_DESUSO_HORAS', 3),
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
    // Colores especiales de la versión familiar.
    'plateado' => ['id' => 'plateado', 'nombre' => 'Plateado', 'hex' => '#c0c7d1'],
    'dorado' => ['id' => 'dorado', 'nombre' => 'Dorado', 'hex' => '#d4a72c'],
    // Casino: el plateado cobra y paga el doble; el dorado, el triple.
    'factores' => ['plateado' => 2, 'dorado' => 3],
    'max_por_color_penitencias' => 3,
    // Casino: hasta 2 personas por color y hasta 3 colores por persona en cada ronda.
    'max_por_color_casino' => 2,
    'colores_por_jugador_casino' => 3,
    'capacidad_maxima' => 20,
    // Sugerencias para la ruleta de penitencias (el creador puede editarlas).
    'penitencias_sugeridas' => [
        'Imitar a un animal durante 20 segundos',
        'Cantar el coro de una canción',
        'Contar un chiste',
        'Bailar 30 segundos sin música',
        'Hablar como robot hasta la próxima ronda',
        'Hacer 10 sentadillas',
        'Decir un trabalenguas tres veces seguidas',
        'Dar un cumplido a cada persona de la mesa',
        'Contar una anécdota graciosa',
        'Lavar los platos de la cena',
        'Imitar a otro familiar con cariño',
    ],
    'premios_sugeridos' => [
        'Elegir la película de la noche',
        'Un postre extra',
        'No lavar platos hoy',
        'Elegir la música del viaje',
        'Un abrazo grupal',
        'Escoger el menú de mañana',
        'Media hora más de juego',
        'Un vale por un favor',
        'Sentarse en el mejor sitio',
        'Una golosina sorpresa',
    ],
];
