<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Inventario\AlertasDeInventario;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AvisarInventario extends Command
{
    protected $signature = 'inventario:avisar';

    protected $description = 'Un resumen por tienda de lo que se está acabando o está por vencer';

    // Solo las tiendas que encendieron alguna alerta: las demás ni se consultan.
    public function handle(AlertasDeInventario $alertas): int
    {
        $tiendas = DB::table('business_inventory_settings')
            ->where(fn ($q) => $q->where('low_stock_alerts', true)->orWhere('expiry_alerts', true))
            ->pluck('business_id');

        $avisados = 0;
        foreach ($tiendas as $id) {
            $avisados += $alertas->avisarA((int) $id);
        }
        $this->info("Productos avisados: {$avisados}");

        return self::SUCCESS;
    }
}
