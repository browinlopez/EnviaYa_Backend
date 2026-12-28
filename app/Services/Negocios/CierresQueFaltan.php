<?php

declare(strict_types=1);

namespace App\Services\Negocios;

use App\Models\Order\OrdersSales;
use App\Services\Inventario\DuenosDeLaTienda;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

// Los días que vendieron y nadie cerró: se generan sin conteo para que el historial no quede con huecos.
class CierresQueFaltan
{
    private const ZONA = 'America/Bogota';

    public function __construct(private readonly CierresDeLaTienda $cierres) {}

    // Un día que falla se registra y se sigue: generar cierres no puede tumbar un despliegue.
    /** @return array{generados: int, fallidos: int} */
    public function generar(?CarbonInterface $hoy = null): array
    {
        $generados = 0;
        $fallidos = 0;
        $duenos = [];

        foreach ($this->dias($hoy) as [$negocioId, $fecha]) {
            if (! array_key_exists($negocioId, $duenos)) {
                // Queda a nombre del dueño: no hay usuario del sistema y `closed_by` apunta a `users`.
                $ids = DuenosDeLaTienda::de($negocioId);
                $duenos[$negocioId] = $ids === [] ? null : min($ids);
            }
            try {
                $id = $this->cierres->generarSinConteo($negocioId, CarbonImmutable::parse($fecha, self::ZONA), $duenos[$negocioId]);
                $generados += $id === null ? 0 : 1;
            } catch (Throwable $e) {
                $fallidos++;
                Log::warning("No se pudo generar el cierre del {$fecha} de la tienda {$negocioId}: ".$e->getMessage());
            }
        }

        return ['generados' => $generados, 'fallidos' => $fallidos];
    }

    // Antes de hoy en Bogotá, con una venta completada o un pedido de la app, y sin ningún cierre.
    /** @return list<array{0: int, 1: string}> */
    public function dias(?CarbonInterface $hoy = null): array
    {
        $hoy = CarbonImmutable::instance($hoy ?? now())->setTimezone(self::ZONA)->startOfDay();
        $dia = "(sales.created_at AT TIME ZONE '".self::ZONA."')::date";

        $completadas = DB::table('sales')->where('sales.status', 'completed')
            ->selectRaw("sales.business_id, {$dia} as dia");
        $pedidos = OrdersSales::query()->withoutEagerLoads()->confirmados()->toBase()
            ->selectRaw("sales.business_id, {$dia} as dia");

        return DB::query()->fromSub($completadas->union($pedidos), 'd')
            ->where('d.dia', '<', $hoy->toDateString())
            ->whereNotExists(fn ($q) => $q->from('cash_day_closings as c')
                ->whereColumn('c.business_id', 'd.business_id')->whereColumn('c.day', 'd.dia'))
            ->orderBy('d.business_id')->orderBy('d.dia')
            ->get(['d.business_id', 'd.dia'])
            ->map(fn ($f) => [(int) $f->business_id, (string) $f->dia])->all();
    }
}
