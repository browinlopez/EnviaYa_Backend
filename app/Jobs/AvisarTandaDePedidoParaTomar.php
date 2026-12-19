<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\AvisoDePedidoParaTomar;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

// Las tandas que no son Oro esperan unos segundos en la cola en vez de bloquear la aceptación.
class AvisarTandaDePedidoParaTomar implements ShouldQueue
{
    use Queueable;

    // Un reintento repetiría el aviso a quien ya lo recibió.
    public int $tries = 1;

    /** @param  list<int>  $domiciliarios */
    public function __construct(public int $orderId, public array $domiciliarios) {}

    public function handle(): void
    {
        AvisoDePedidoParaTomar::avisarSiSigue($this->orderId, $this->domiciliarios);
    }
}
