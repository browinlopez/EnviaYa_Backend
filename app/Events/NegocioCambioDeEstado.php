<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

// La tienda se apaga en un teléfono y los demás del mismo negocio lo saben al instante.
class NegocioCambioDeEstado implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public int $negocioId,
        public bool $recibiendo,
        public ?string $hasta,
        public string $cambio,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('business.'.$this->negocioId);
    }

    public function broadcastAs(): string
    {
        return 'negocio.estado';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'business_id' => $this->negocioId,
            'accepting_orders' => $this->recibiendo,
            'accepting_until' => $this->hasta,
            'accepting_changed_at' => $this->cambio,
        ];
    }
}
