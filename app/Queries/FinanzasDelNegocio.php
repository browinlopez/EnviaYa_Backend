<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Order\OrdersSales;
use App\Services\Ajustes;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/*
| La salud de la plata de UN negocio, para que la central supervise sin editar.
|
| Todo es de solo lectura y sale de lo que el tendero ya mueve en su panel:
| caja y cierres, fiado a clientes, gastos y el margen de lo entregado. El admin
| no toca nada de esto —es la operación del tendero—, solo lo mira para decidir.
*/
class FinanzasDelNegocio
{
    /** Caja: la sesión abierta (si hay) y los últimos cierres con su descuadre. */
    public static function caja(int $negocio): array
    {
        $abierta = DB::table('cash_register_sessions as s')
            ->leftJoin('v_cash_session_balances as v', 'v.session_id', '=', 's.id')
            ->where('s.business_id', $negocio)
            ->whereNull('s.closed_at')
            ->orderByDesc('s.opened_at')
            ->first(['s.opened_at', 's.opening_amount', 'v.expected_amount']);

        $cierres = DB::table('v_cash_session_balances')
            ->where('business_id', $negocio)
            ->whereNotNull('closed_at')
            ->orderByDesc('closed_at')
            ->limit(5)
            ->get(['closed_at', 'expected_amount', 'counted_amount', 'difference']);

        return [
            'sesion_abierta' => $abierta ? [
                'opened_at' => $abierta->opened_at,
                'opening_amount' => (float) $abierta->opening_amount,
                'expected_amount' => $abierta->expected_amount !== null ? (float) $abierta->expected_amount : null,
            ] : null,
            'cierres' => $cierres->map(fn ($c) => [
                'closed_at' => $c->closed_at,
                'expected_amount' => (float) $c->expected_amount,
                'counted_amount' => (float) $c->counted_amount,
                'difference' => (float) $c->difference,
            ])->values(),
        ];
    }

    /** Fiado: cuánto le deben los clientes y quiénes. */
    public static function fiado(int $negocio): array
    {
        $filas = DB::table('v_store_credit_balances as b')
            ->leftJoin('users as u', 'u.id', '=', 'b.user_id')
            ->where('b.business_id', $negocio)
            ->where('b.balance', '>', 0)
            ->orderByDesc('b.balance')
            ->get(['u.name', 'b.balance', 'b.credit_limit', 'b.available']);

        return [
            'total' => (float) $filas->sum('balance'),
            'deudores' => $filas->count(),
            'lista' => $filas->take(10)->map(fn ($r) => [
                'name' => $r->name ?? 'Cliente',
                'balance' => (float) $r->balance,
                'credit_limit' => (float) $r->credit_limit,
                'available' => (float) $r->available,
            ])->values(),
        ];
    }

    /** Gastos: los fijos vigentes y el total mensual. */
    public static function gastos(int $negocio): array
    {
        $hoy = now()->toDateString();

        $activos = DB::table('business_expenses')
            ->where('business_id', $negocio)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $hoy))
            ->orderByDesc('amount')
            ->get(['type', 'name', 'amount', 'frequency']);

        $mensual = $activos->where('frequency', 'mensual')->sum('amount');

        return [
            'total_mensual' => (float) $mensual,
            'lista' => $activos->map(fn ($g) => [
                'type' => $g->type,
                'name' => $g->name,
                'amount' => (float) $g->amount,
                'frequency' => $g->frequency,
            ])->values(),
        ];
    }

    /**
     * Margen de lo ENTREGADO por domicilio en el periodo: ventas, costo, margen
     * y la comisión de la plataforma. El estado «entregado» es computado, así
     * que se filtra sobre la vista de pedidos (`PedidosComoAntes`), no sobre la
     * columna cruda `sales.status`. El mostrador (POS) no entra acá: vive en
     * Reportes por su propio canal.
     */
    public static function margen(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): array
    {
        $fila = PedidosComoAntes::tabla('o')
            ->join('sale_items as si', 'si.sale_id', '=', 'o.orderSales_id')
            ->where('si.business_id', $negocio)
            ->where('o.state', OrdersSales::ENTREGADO)
            ->whereBetween('o.sale_date', [$desde, $hasta])
            ->selectRaw('COALESCE(SUM(si.line_total),0) as ventas, COALESCE(SUM(si.unit_cost * si.quantity),0) as costo')
            ->first();

        $ventas = (float) ($fila->ventas ?? 0);
        $costo = (float) ($fila->costo ?? 0);
        $tasa = (float) Ajustes::valor('operacion.comision_plataforma');

        return [
            'ventas' => $ventas,
            'costo' => $costo,
            'margen_bruto' => $ventas - $costo,
            'comision_plataforma' => round($ventas * $tasa, 2),
            'tasa_comision' => $tasa,
        ];
    }
}
