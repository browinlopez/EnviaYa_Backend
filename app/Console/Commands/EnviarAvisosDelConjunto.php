<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Conjuntos\AlertasDelConjunto;
use App\Services\Conjuntos\AvisosProgramados;
use Illuminate\Console\Command;

class EnviarAvisosDelConjunto extends Command
{
    protected $signature = 'conjuntos:avisos';

    protected $description = 'Publica los avisos programados de los conjuntos y envía sus alertas';

    public function handle(AvisosProgramados $avisos, AlertasDelConjunto $alertas): int
    {
        $this->info("  Avisos publicados: {$avisos->enviar()}. Alertas enviadas: {$alertas->enviar()}.");

        return self::SUCCESS;
    }
}
