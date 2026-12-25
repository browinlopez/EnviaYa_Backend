<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Identidad\BajaDeLaCuenta;
use Illuminate\Console\Command;

// Las bajas viejas solo cerraban la cuenta; esto borra lo que la web promete borrar.
class RepasarBajas extends Command
{
    protected $signature = 'cuentas:repasar-bajas
        {--aplicar : Borra; sin esto solo cuenta}
        {--si : No pregunta antes de borrar}';

    protected $description = 'Cuenta (o borra) los datos que dejaron las cuentas dadas de baja antes';

    public function handle(BajaDeLaCuenta $baja): int
    {
        $bajas = $baja->dadasDeBaja();
        $pendientes = [];
        $enEspera = 0;
        $totales = [];

        foreach ($bajas as $id) {
            $queda = $baja->loQueQueda($id);
            if (array_sum($queda) === 0) {
                continue;
            }
            if ($baja->pedidosSinTerminar($id) > 0) {
                $enEspera++;

                continue;
            }
            $pendientes[] = $id;
            foreach ($queda as $que => $n) {
                $totales[$que] = ($totales[$que] ?? 0) + $n;
            }
        }

        $this->line('  Cuentas dadas de baja        '.count($bajas));
        $this->line('  Con datos por borrar         '.count($pendientes));
        $this->line("  En espera por un pedido      {$enEspera}");
        foreach ($totales as $que => $n) {
            $this->line('    '.str_pad($que, 14).$n);
        }

        if (! $this->option('aplicar')) {
            $this->warn('  Solo se contó: no se tocó nada. Para borrar, --aplicar.');

            return self::SUCCESS;
        }
        if ($pendientes === []) {
            return self::SUCCESS;
        }
        if (! $this->option('si') && ! $this->confirm('¿Borrar esos datos? No se puede deshacer.')) {
            return self::FAILURE;
        }

        foreach ($pendientes as $id) {
            $baja->repasar($id);
        }
        $this->info('  Repasadas '.count($pendientes).' cuentas.');

        return self::SUCCESS;
    }
}
