<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Conjuntos\AlarmaDeVehiculos;
use Illuminate\Console\Command;

class AvisarVehiculosSinSalir extends Command
{
    protected $signature = 'porteria:vehiculos-sin-salir';

    protected $description = 'Avisa a la portería de los vehículos de visita que ya deben salir';

    public function handle(AlarmaDeVehiculos $alarma): int
    {
        $this->info('  Vehículos avisados: '.$alarma->avisar());

        return self::SUCCESS;
    }
}
