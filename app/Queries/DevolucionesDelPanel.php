<?php

declare(strict_types=1);

namespace App\Queries;

use App\Services\Devoluciones\RegistroDeLaDevolucion;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// Devoluciones de todas las tiendas y el saldo a favor que dejaron, para que Contabilidad cuadre.
class DevolucionesDelPanel
{
    // «fiado» no es un destino guardado: es el medio original cuando la venta se fió.
    public const DESTINOS = ['saldo', 'medio_original', 'efectivo', 'transferencia', 'fiado'];

    public static function devoluciones(?int $negocio = null, ?string $destino = null): Builder
    {
        $delFiado = self::sqlDelFiado();

        return DB::table('returns as r')
            ->join('sales as s', 's.id', '=', 'r.sale_id')
            ->leftJoin('businesses as b', 'b.id', '=', 'r.business_id')
            ->leftJoin('buyers as by', 'by.id', '=', 's.buyer_id')
            ->leftJoin('users as bu', 'bu.id', '=', 'by.user_id')
            ->leftJoin('users as qu', 'qu.id', '=', 'r.requested_by')
            ->when($negocio, fn ($w) => $w->where('r.business_id', $negocio))
            ->when($destino === 'fiado', fn ($w) => $w->whereRaw("{$delFiado} > 0"))
            ->when($destino === 'medio_original', fn ($w) => $w->whereRaw("{$delFiado} < r.amount"))
            ->when(in_array($destino, self::DESTINOS, true) && $destino !== 'fiado', fn ($w) => $w->where('r.destination', $destino))
            ->selectRaw("{$delFiado} AS del_fiado")
            ->addSelect(['r.id', 'r.created_at', 'r.sale_id', 's.channel', 'r.business_id', 'b.name as business_name',
                'bu.name as buyer_name', 'r.reason', 'r.cause', 'r.destination', 'r.status', 'r.notes', 'r.amount',
                'r.paid_by_store', 'r.settlement_adjustment', 'r.damaged_cost', 'r.settlement_id',
                'qu.name as registered_by']);
    }

    /** @return array{devuelto: float, devoluciones: int, a_saldo: float, del_fiado: float, pagado_por_la_tienda: float, merma: float} */
    public static function resumenDeDevoluciones(Builder $filtrada): array
    {
        $delFiado = self::sqlDelFiado();
        // Lo rebajado del fiado no salió como plata: va aparte y no suma en «Devuelto».
        $fila = self::sinColumnas($filtrada)->selectRaw(
            "COALESCE(SUM(r.amount - {$delFiado}), 0) AS devuelto, COUNT(*) AS n,
             COALESCE(SUM({$delFiado}), 0) AS del_fiado,
             COALESCE(SUM(r.amount) FILTER (WHERE r.destination = 'saldo'), 0) AS a_saldo,
             COALESCE(SUM(r.paid_by_store), 0) AS pagado, COALESCE(SUM(r.damaged_cost), 0) AS merma",
        )->first();

        return [
            'devuelto' => round((float) ($fila->devuelto ?? 0), 2),
            'devoluciones' => (int) ($fila->n ?? 0),
            'a_saldo' => round((float) ($fila->a_saldo ?? 0), 2),
            'del_fiado' => round((float) ($fila->del_fiado ?? 0), 2),
            'pagado_por_la_tienda' => round((float) ($fila->pagado ?? 0), 2),
            'merma' => round((float) ($fila->merma ?? 0), 2),
        ];
    }

    // Solo las cuentas con plata: la que quedó en cero ya no le debe nada a nadie.
    public static function saldos(?int $negocio = null): Builder
    {
        return DB::table('v_customer_balances as v')
            ->leftJoin('businesses as b', 'b.id', '=', 'v.business_id')
            ->leftJoin('users as u', 'u.id', '=', 'v.user_id')
            ->where('v.balance', '<>', 0)
            ->when($negocio, fn ($w) => $w->where('v.business_id', $negocio))
            ->select(['v.customer_balance_id', 'v.business_id', 'b.name as business_name', 'v.user_id',
                'u.name as customer_name', 'u.phone', 'v.balance'])
            ->selectSub(fn ($q) => $q->from('customer_balance_movements as m')
                ->whereColumn('m.customer_balance_id', 'v.customer_balance_id')->selectRaw('max(m.created_at)'), 'last_movement_at');
    }

    /** @return array{total: float, clientes: int, tiendas: int} */
    public static function resumenDeSaldos(Builder $filtrada): array
    {
        $fila = self::sinColumnas($filtrada)
            ->selectRaw('COALESCE(SUM(v.balance), 0) AS total, COUNT(*) AS n, COUNT(DISTINCT v.business_id) AS tiendas')->first();

        return [
            'total' => round((float) ($fila->total ?? 0), 2),
            'clientes' => (int) ($fila->n ?? 0),
            'tiendas' => (int) ($fila->tiendas ?? 0),
        ];
    }

    // Lo que la devolución rebajó de la deuda del fiado (marca `fiado:` de RegistroDeLaDevolucion).
    private static function sqlDelFiado(): string
    {
        return "(SELECT COALESCE(SUM(pr.amount), 0) FROM payment_refunds pr WHERE pr.return_id = r.id
            AND pr.provider_refund_id LIKE '".RegistroDeLaDevolucion::POR_FIADO."%')";
    }

    private static function sinColumnas(Builder $filtrada): Builder
    {
        $base = clone $filtrada;
        $base->columns = null;
        $base->bindings['select'] = [];
        $base->orders = null;
        $base->bindings['order'] = [];

        return $base;
    }
}
