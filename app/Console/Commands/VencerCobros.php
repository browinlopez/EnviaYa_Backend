<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\CobrosVencidos;
use Illuminate\Console\Command;

class VencerCobros extends Command
{
    protected $signature = 'pagos:vencer-cobros';

    protected $description = 'Pregunta a Bold por los cobros en línea abiertos hace más de una hora: confirma o suelta';

    public function handle(CobrosVencidos $vencidos): int
    {
        $cuenta = $vencidos->barrer();

        $this->info(sprintf(
            'Cobrados: %d · soltados: %d · sin respuesta de Bold: %d',
            $cuenta[CobrosVencidos::COBRADO],
            $cuenta[CobrosVencidos::SOLTADO],
            $cuenta[CobrosVencidos::SIN_RESPUESTA],
        ));

        return self::SUCCESS;
    }
}
