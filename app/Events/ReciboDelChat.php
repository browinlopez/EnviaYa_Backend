<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

// Hasta qué mensaje le llegó a alguien y hasta cuál leyó.
class ReciboDelChat implements ShouldBroadcastNow
{
    use Dispatchable;

    /** @param  list<int>  $personas */
    public function __construct(
        public int $chatId,
        public int $userId,
        public int $entregadoHasta,
        public int $leidoHasta,
        public array $personas,
        public ?int $negocioId,
    ) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        $canales = [new PrivateChannel('chat.'.$this->chatId)];
        foreach ($this->personas as $persona) {
            $canales[] = new PrivateChannel('App.Models.User.'.$persona);
        }
        // Por aquí se enteran las administradoras, sin abrirles el canal del dueño.
        if ($this->negocioId !== null) {
            $canales[] = new PrivateChannel('negocio.'.$this->negocioId.'.panel');
        }

        return $canales;
    }

    public function broadcastAs(): string
    {
        return 'chat.recibo';
    }

    /** @return array<string, int|null> */
    public function broadcastWith(): array
    {
        return [
            'chat_id' => $this->chatId, 'business_id' => $this->negocioId, 'user_id' => $this->userId,
            'entregado_hasta' => $this->entregadoHasta, 'leido_hasta' => $this->leidoHasta,
        ];
    }
}
