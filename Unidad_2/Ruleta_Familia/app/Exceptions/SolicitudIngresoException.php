<?php

namespace App\Exceptions;

class SolicitudIngresoException extends RuletaException
{
    protected string $campo = 'solicitud';

    public function __construct(string $mensaje = 'Esa solicitud ya fue atendida o cancelada.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
