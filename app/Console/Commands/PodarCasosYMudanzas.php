<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Conjuntos\AlertasDelConjunto;
use App\Services\Conjuntos\AsambleaDelConjunto;
use App\Services\Conjuntos\CarteraDelConjunto;
use App\Services\Conjuntos\CasosDelConjunto;
use App\Services\Conjuntos\CensoDelConjunto;
use App\Services\Conjuntos\ConvivenciaDelConjunto;
use App\Services\Conjuntos\MudanzasDelConjunto;
use App\Services\FotosDeCasos;
use Illuminate\Console\Command;

class PodarCasosYMudanzas extends Command
{
    protected $signature = 'conjuntos:podar-casos';

    protected $description = 'Borra fotos y placas con más de 90 días y casos y llamados cerrados hace más de dos años, desactiva el censo de quien ya se mudó y borra el de las cuentas cerradas hace seis meses';

    public function handle(FotosDeCasos $fotos, MudanzasDelConjunto $mudanzas, CasosDelConjunto $casos, CensoDelConjunto $censo, ConvivenciaDelConjunto $convivencia, CarteraDelConjunto $cartera, AlertasDelConjunto $alertas, AsambleaDelConjunto $asambleas): int
    {
        $this->info("Fotos borradas: {$fotos->podar()}. Placas olvidadas: {$mudanzas->olvidarPlacas()}. Casos borrados: {$casos->podar()}. Censos desactivados: {$censo->desactivarLosDeQuienesSeFueron()}. Censos borrados: {$censo->borrarLosDeCuentasCerradas()}. Llamados borrados: {$convivencia->podar()}. Archivos de cartera olvidados: {$cartera->olvidarArchivos()}. Alertas olvidadas: {$alertas->podar()}. Cédulas de apoderados olvidadas: {$asambleas->podar()}.");

        return self::SUCCESS;
    }
}
