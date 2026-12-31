<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Conjunto\ComplexNoticeSetting;
use App\Services\Conjuntos\CuotasDelConjunto;
use App\Services\Conjuntos\InteresesDeMora;
use App\Services\Conjuntos\ModulosDelConjunto;
use App\Services\Conjuntos\MultasDelConjunto;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class CobrarEnLosConjuntos extends Command
{
    protected $signature = 'conjuntos:cobros';

    protected $description = 'Cobra la cuota del mes y los intereses, y deja en firme las multas que nadie apeló';

    public function handle(ModulosDelConjunto $modulos, CuotasDelConjunto $cuotas, InteresesDeMora $intereses, MultasDelConjunto $multas): int
    {
        $ahora = CarbonImmutable::now((string) config('app.timezone'));
        [$cobros, $firmes] = [0, 0];
        foreach (DB::table('residential_complexes')->orderBy('id')->pluck('id') as $id) {
            $id = (int) $id;
            // Cobrar avisa a todo el conjunto: espera al horario que escogió.
            if (! ComplexNoticeSetting::de($id)->deja($ahora)) {
                continue;
            }
            try {
                if ($modulos->prendido($id, ModulosDelConjunto::RECAUDO)) {
                    // Primero los intereses: son del mes pasado.
                    $cobros += $intereses->cobrarSiToca($id) ? 1 : 0;
                    $cobros += $cuotas->cobrarSiToca($id) ? 1 : 0;
                }
                if ($modulos->prendido($id, ModulosDelConjunto::CONVIVENCIA)) {
                    $firmes += $multas->enFirmeLasVencidas($id);
                }
            } catch (Throwable $e) {
                // Un conjunto con problemas no deja sin cobrar a los demás.
                report($e);
            }
        }
        $this->info("  Cobros: {$cobros}. Multas en firme: {$firmes}.");

        return self::SUCCESS;
    }
}
