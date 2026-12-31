<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Notification;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

// El timbre de la tienda en su propio canal: lo oyen dueño y administradoras, nunca lo personal del dueño.
class AvisoDeLaTienda implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Notification $aviso, public int $negocioId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('negocio.'.$this->negocioId.'.panel');
    }

    public function broadcastAs(): string
    {
        return 'aviso.tienda';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'notification_id' => $this->aviso->notification_id,
            'business_id' => $this->negocioId,
            'tipo' => $this->aviso->tipo,
            'message' => $this->aviso->message,
            'datos' => $this->aviso->datos,
            'date' => (string) $this->aviso->date,
        ];
    }
}
