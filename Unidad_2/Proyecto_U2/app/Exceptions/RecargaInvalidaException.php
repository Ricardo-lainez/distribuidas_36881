<?php

namespace App\Exceptions;

class RecargaInvalidaException extends RuletaException
{
    protected string $campo = 'monto';

    public function __construct(string $mensaje = 'Recarga desde $5 sin superar $1.000.000 de saldo simulado.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
