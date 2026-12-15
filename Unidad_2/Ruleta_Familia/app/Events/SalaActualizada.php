<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\Log;
use Throwable;

class SalaActualizada implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public string $codigo) {}

    public function broadcastOn(): Channel
    {
        return new Channel('sala.'.$this->codigo);
    }

    // Se notifica después de confirmar la transacción. Una caída de Reverb
    // no debe convertir una apuesta ya guardada en un aparente error.
    public static function notificar(string $codigo): void
    {
        try {
            static::dispatch($codigo);
        } catch (Throwable $exception) {
            Log::channel('ruleta')->error('No se pudo avisar por WebSocket', ['sala' => $codigo, 'error' => $exception->getMessage()]);
            report($exception);
        }
    }
}
