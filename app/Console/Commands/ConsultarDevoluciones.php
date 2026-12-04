<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\DevolucionDelPedido;
use Illuminate\Console\Command;

// El reembolso solicitado a Bold no se queda «solicitada» para siempre.
class ConsultarDevoluciones extends Command
{
    protected $signature = 'pagos:consultar-devoluciones';

    protected $description = 'Pregunta a Bold por los reembolsos de tarjeta en curso y los cierra cuando contesta';

    public function handle(DevolucionDelPedido $devoluciones): int
    {
        $this->info(sprintf('Reembolsos consultados: %d', $devoluciones->consultarSolicitadas()));

        return self::SUCCESS;
    }
}
