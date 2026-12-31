<?php

declare(strict_types=1);

namespace App\Events;

use App\Services\AvisosAtendidos;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

// Baja la campana y quita la notificación en todos los equipos de esa persona.
class AvisosActualizados implements ShouldBroadcast
{
    use Dispatchable;

    /** @param  list<int>  $avisos */
    public function __construct(public int $userId, public array $avisos, public string $como) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('App.Models.User.'.$this->userId);
    }

    public function broadcastAs(): string
    {
        return 'avisos.atendidos';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['avisos' => $this->avisos, 'atendido' => $this->como, 'atendido_texto' => AvisosAtendidos::TEXTOS[$this->como] ?? null];
    }
}
