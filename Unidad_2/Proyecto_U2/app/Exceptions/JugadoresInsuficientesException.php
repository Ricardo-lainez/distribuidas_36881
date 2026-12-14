<?php

namespace App\Exceptions;

class JugadoresInsuficientesException extends RuletaException
{
    protected string $campo = 'sala';

    public function __construct(string $mensaje = 'Se necesitan al menos dos jugadores.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
