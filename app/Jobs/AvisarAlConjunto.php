<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Avisos;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

// Un comunicado puede ir a cientos de vecinos: en la cola no detiene a quien lo publica.
class AvisarAlConjunto implements ShouldQueue
{
    use Queueable;

    // Un reintento repetiría el aviso a quien ya lo recibió.
    public int $tries = 1;

    /**
     * @param  list<int>  $vecinos
     * @param  array<string, mixed>  $datos
     */
    public function __construct(public array $vecinos, public string $tipo, public string $mensaje, public array $datos = []) {}

    public function handle(): void
    {
        foreach ($this->vecinos as $vecino) {
            Avisos::para($vecino, $this->tipo, $this->mensaje, $this->datos);
        }
    }
}
