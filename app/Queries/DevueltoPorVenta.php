<?php

declare(strict_types=1);

namespace App\Queries;

use App\Services\Devoluciones\CuentaDeLaDevolucion;
use App\Services\Devoluciones\RegistroDeLaDevolucion;
use Illuminate\Support\Facades\DB;

// Lo devuelto de cada venta: la plata (caja, transferencia, tarjeta, fiado) y aparte el saldo.
final class DevueltoPorVenta
{
    /**
     * @param  list<int>  $ventas
     * @return array<int, array{plata: float, saldo: float}>
     */
    public static function de(array $ventas): array
    {
        if ($ventas === []) {
            return [];
        }

        $saldo = "pr.provider_refund_id LIKE '".RegistroDeLaDevolucion::POR_SALDO."%'";

        return DB::table('payment_refunds as pr')->join('returns as r', 'r.id', '=', 'pr.return_id')
            ->whereIn('r.sale_id', $ventas)->whereIn('r.status', CuentaDeLaDevolucion::HECHAS)->where('pr.status', '<>', 'failed')
            ->groupBy('r.sale_id')
            ->selectRaw("r.sale_id, COALESCE(SUM(pr.amount) FILTER (WHERE {$saldo}), 0) as saldo")
            ->selectRaw("COALESCE(SUM(pr.amount) FILTER (WHERE pr.provider_refund_id IS NULL OR NOT ({$saldo})), 0) as plata")
            ->get()
            ->mapWithKeys(fn ($f) => [(int) $f->sale_id => ['plata' => round((float) $f->plata, 2), 'saldo' => round((float) $f->saldo, 2)]])
            ->all();
    }

    // Por línea: cuánto se devolvió con plata, cuánto a saldo y cuánto se cambió por uno nuevo.
    /** @return array<int, array{plata: float, saldo: float, cambiada: float}> */
    public static function porLinea(int $ventaId): array
    {
        $lineas = [];
        $devueltas = DB::table('return_items as i')->join('returns as r', 'r.id', '=', 'i.return_id')
            ->where('r.sale_id', $ventaId)->whereIn('r.status', CuentaDeLaDevolucion::HECHAS)
            ->groupBy('i.sale_item_id')
            ->selectRaw("i.sale_item_id, COALESCE(SUM(i.quantity) FILTER (WHERE r.destination = 'saldo'), 0) as saldo")
            ->selectRaw("COALESCE(SUM(i.quantity) FILTER (WHERE r.destination IS DISTINCT FROM 'saldo'), 0) as plata")
            ->get();
        foreach ($devueltas as $d) {
            $lineas[(int) $d->sale_item_id] = ['plata' => round((float) $d->plata, 3), 'saldo' => round((float) $d->saldo, 3), 'cambiada' => 0.0];
        }

        $cambios = DB::table('sale_exchanges')->where('sale_id', $ventaId)->where('mode', 'mismo')
            ->groupBy('sale_item_id')->selectRaw('sale_item_id, SUM(quantity) as cantidad')->get();
        foreach ($cambios as $c) {
            $lineas[(int) $c->sale_item_id] ??= ['plata' => 0.0, 'saldo' => 0.0, 'cambiada' => 0.0];
            $lineas[(int) $c->sale_item_id]['cambiada'] = round((float) $c->cantidad, 3);
        }

        return $lineas;
    }
}
