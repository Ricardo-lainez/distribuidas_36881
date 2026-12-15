<?php

namespace App\Exceptions;

class JugadorExpulsadoException extends RuletaException
{
    protected string $campo = 'sala';

    public function __construct(string $mensaje = 'El administrador te retiró de esta sala; no puedes volver a entrar.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
