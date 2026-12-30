<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Operacion\Settlement;
use App\Services\LiquidacionService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;

// El corte de ayer en borrador: un error aprobado solo se descubre cuando la plata ya salió.
class LiquidarElDia extends Command
{
    protected $signature = 'liquidaciones:diarias
        {--fecha= : El día a liquidar (Y-m-d). Por defecto, ayer}
        {--tipo=  : business o domiciliary. Por defecto, solo las tiendas}';

    protected $description = 'Genera en borrador las liquidaciones de las tiendas del día anterior';

    public function handle(LiquidacionService $liquidaciones): int
    {
        // Ayer y no hoy: corre de madrugada y el día de hoy sigue abierto.
        $fecha = $this->option('fecha')
            ? Carbon::parse($this->option('fecha'))->toDateString()
            : Carbon::yesterday()->toDateString();

        // Al domiciliario solo se le pagan bonificaciones (dueño, 2026-12-30): su corte se hace a mano.
        $tipos = [$this->option('tipo') ?: 'business'];

        foreach ($tipos as $tipo) {
            if (! array_key_exists($tipo, Settlement::TIPOS)) {
                $this->error("Tipo no válido: {$tipo}");

                return self::FAILURE;
            }
        }

        $this->info("Liquidando {$fecha}…");
        $generadas = 0;
        $saltadas = 0;

        foreach ($tipos as $tipo) {
            $columna = $tipo === 'business' ? 'business_id' : 'courier_id';
            $destinatarios = $liquidaciones->ventasSinLiquidar(Settlement::TIPOS[$tipo], null, $fecha, $fecha)
                ->get()->pluck($columna)->filter()->unique();

            foreach ($destinatarios as $id) {
                try {
                    $liq = $liquidaciones->generar($tipo, (int) $id, $fecha, $fecha)->toArray();
                    $generadas++;
                    $this->line(sprintf('  %-12s #%-4s %s pedidos · neto %s', $tipo, $id, $liq['orders_count'],
                        number_format((float) $liq['net_payable'], 0, ',', '.')));
                } catch (RuntimeException) {
                    // Ya liquidado o sin ventas que liquidar: un día sin ventas no es un fallo.
                    $saltadas++;
                }
            }
        }

        $this->newLine();
        $this->info("{$generadas} liquidaciones en borrador · {$saltadas} sin nada que liquidar.");
        Log::info('Liquidaciones diarias generadas', ['fecha' => $fecha, 'generadas' => $generadas, 'saltadas' => $saltadas]);

        return self::SUCCESS;
    }
}
