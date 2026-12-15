<?php

namespace App\Exceptions;

class NombreRepetidoException extends RuletaException
{
    protected string $campo = 'codigo';

    public function __construct(string $mensaje = 'Ya hay un jugador con tu nombre en esa sala.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
