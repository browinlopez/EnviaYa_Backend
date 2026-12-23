<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Conjuntos\PaquetesDeLaPorteria;
use Illuminate\Console\Command;

class PodarFotosDePaquetes extends Command
{
    protected $signature = 'paquetes:podar-fotos';

    protected $description = 'Borra las fotos de paquetes de la portería con más de 90 días';

    public function handle(PaquetesDeLaPorteria $paquetes): int
    {
        $this->info('Fotos borradas: '.$paquetes->podarFotos());

        return self::SUCCESS;
    }
}
