<?php

namespace App\Exceptions;

class JugadoresNoListosException extends RuletaException
{
    protected string $campo = 'sala';

    public function __construct(string $mensaje = 'Todos deben estar conectados y marcarse como listos.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
