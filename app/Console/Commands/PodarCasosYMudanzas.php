<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Conjuntos\CasosDelConjunto;
use App\Services\Conjuntos\CensoDelConjunto;
use App\Services\Conjuntos\MudanzasDelConjunto;
use App\Services\FotosDeCasos;
use Illuminate\Console\Command;

class PodarCasosYMudanzas extends Command
{
    protected $signature = 'conjuntos:podar-casos';

    protected $description = 'Borra fotos y placas con más de 90 días y casos del conjunto cerrados hace más de dos años, y el censo de quien ya se mudó';

    public function handle(FotosDeCasos $fotos, MudanzasDelConjunto $mudanzas, CasosDelConjunto $casos, CensoDelConjunto $censo): int
    {
        $this->info("Fotos borradas: {$fotos->podar()}. Placas olvidadas: {$mudanzas->olvidarPlacas()}. Casos borrados: {$casos->podar()}. Censos borrados: {$censo->podar()}.");

        return self::SUCCESS;
    }
}
