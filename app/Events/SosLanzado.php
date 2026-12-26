<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Operacion\SafetyIncident;
use App\Queries\SosDeLaTorre;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

// Al instante y no por la cola, como OrderStatusUpdated: un SOS que espera a un worker no sirve.
class SosLanzado implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /** @param  array<string, mixed>  $fila  la misma fila que lista la Torre */
    public function __construct(public array $fila) {}

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('admin.torre')];
    }

    public function broadcastAs(): string
    {
        return 'sos.lanzado';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return $this->fila;
    }

    public static function de(SafetyIncident $incidente): self
    {
        return new self(app(SosDeLaTorre::class)->fila((int) $incidente->id) ?? ['id' => $incidente->id]);
    }
}
