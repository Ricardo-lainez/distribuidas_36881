<?php

namespace App\Exceptions;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Base de las reglas del juego que se rechazan.
 *
 * Al lanzarse dentro de DB::transaction se deshace todo lo hecho en la
 * transacción (atomicidad). Laravel llama a report() para registrar el
 * rechazo y a render() para responder en el mismo formato que una
 * validación: 422 + errors.{campo} en JSON, o volver con el error en HTML.
 */
abstract class RuletaException extends RuntimeException
{
    protected string $campo = 'sala';

    // 422 para reglas del juego; las de permisos (AccesoDenegadoException) usan 403.
    protected int $estado = 422;

    public function __construct(string $mensaje, ?string $campo = null)
    {
        parent::__construct($mensaje);
        if ($campo !== null) {
            $this->campo = $campo;
        }
    }

    public function campo(): string
    {
        return $this->campo;
    }

    public function report(): void
    {
        Log::channel('ruleta')->warning('Regla rechazada: '.class_basename($this), [
            'campo' => $this->campo,
            'mensaje' => $this->getMessage(),
            'ruta' => request()?->path(),
            'usuario' => auth('api')->id(),
        ]);
    }

    public function render(Request $request)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $this->getMessage(),
                'errors' => [$this->campo => [$this->getMessage()]],
            ], $this->estado);
        }

        return back()->withInput($request->except('_token'))->withErrors([$this->campo => $this->getMessage()]);
    }
}
