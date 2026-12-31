<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PreordenesVencidas;
use Illuminate\Console\Command;

// Decisión del dueño (2026-12-29): la preorden confirmada no se queda abierta para siempre.
class VencerPreordenes extends Command
{
    protected $signature = 'preordenes:vencer';

    protected $description = 'Anula las preórdenes vencidas (1 hora sin pagar, 2 horas sin respuesta) y recuerda a los 15 minutos';

    public function handle(PreordenesVencidas $vencidas): int
    {
        $this->info('  Preórdenes anuladas: '.$vencidas->barrer());

        return self::SUCCESS;
    }
}
