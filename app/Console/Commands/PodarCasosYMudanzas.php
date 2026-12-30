<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Conjuntos\CasosDelConjunto;
use App\Services\Conjuntos\MudanzasDelConjunto;
use App\Services\FotosDeCasos;
use Illuminate\Console\Command;

class PodarCasosYMudanzas extends Command
{
    protected $signature = 'conjuntos:podar-casos';

    protected $description = 'Borra fotos y placas con más de 90 días y casos del conjunto cerrados hace más de dos años';

    public function handle(FotosDeCasos $fotos, MudanzasDelConjunto $mudanzas, CasosDelConjunto $casos): int
    {
        $this->info("Fotos borradas: {$fotos->podar()}. Placas olvidadas: {$mudanzas->olvidarPlacas()}. Casos borrados: {$casos->podar()}.");

        return self::SUCCESS;
    }
}
