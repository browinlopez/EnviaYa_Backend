<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

// Sin cola y en su canal: el domiciliario está en la puerta esperando saber si ya puede entregar.
class PagoConDatafono implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $userId,
        public int $pedidoId,
        public bool $pagado,
        public float $monto,
        public string $mensaje,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('App.Models.User.'.$this->userId);
    }

    public function broadcastAs(): string
    {
        return 'datafono.pago';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'order_id' => $this->pedidoId,
            'payment_method_id' => 8,
            'status' => $this->pagado ? 'succeeded' : 'failed',
            'payment_status' => $this->pagado ? 'APPROVED' : 'REJECTED',
            'paid' => $this->pagado,
            'amount' => $this->monto,
            'message' => $this->mensaje,
        ];
    }
}
