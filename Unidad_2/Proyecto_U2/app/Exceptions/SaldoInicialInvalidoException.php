<?php

namespace App\Exceptions;

class SaldoInicialInvalidoException extends RuletaException
{
    protected string $campo = 'monto';

    public function __construct(string $mensaje = 'El saldo inicial debe estar entre $5 y $1.000.000.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
