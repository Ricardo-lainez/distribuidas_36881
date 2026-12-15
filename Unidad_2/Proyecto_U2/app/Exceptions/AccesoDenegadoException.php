<?php

namespace App\Exceptions;

/**
 * El usuario del token no tiene permiso para esa acción en la sala
 * (no pertenece, fue retirado o no es el administrador). Responde 403.
 */
class AccesoDenegadoException extends RuletaException
{
    protected string $campo = 'sala';

    protected int $estado = 403;

    public function __construct(string $mensaje = 'No tienes permiso para hacer eso en esta sala.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
