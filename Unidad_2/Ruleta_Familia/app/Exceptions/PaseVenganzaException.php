<?php

namespace App\Exceptions;

class PaseVenganzaException extends RuletaException
{
    protected string $campo = 'venganza';

    public function __construct(string $mensaje = 'No puedes usar el pase de venganza ahora.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
