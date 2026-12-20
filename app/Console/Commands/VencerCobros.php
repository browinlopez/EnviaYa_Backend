<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\CobrosVencidos;
use Illuminate\Console\Command;

// ADR-006 hecho 14: lo que Bold no cobró en el plazo deja de apartar inventario y cupón.
class VencerCobros extends Command
{
    protected $signature = 'pagos:vencer-cobros';

    protected $description = 'Consulta a Bold los cobros en línea abiertos hace más de una hora y los QR de la puerta ya vencidos: captura o vence';

    public function handle(CobrosVencidos $vencidos): int
    {
        $cuenta = $vencidos->barrer();

        $this->info(sprintf(
            '  Cobrados: %d · vencidos: %d · sin respuesta de Bold: %d',
            $cuenta[CobrosVencidos::COBRADO],
            $cuenta[CobrosVencidos::VENCIDO],
            $cuenta[CobrosVencidos::SIN_RESPUESTA],
        ));

        return self::SUCCESS;
    }
}
