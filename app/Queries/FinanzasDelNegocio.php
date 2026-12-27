<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Order\OrdersSales;
use App\Services\Ajustes;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

// Solo lectura: la plata la opera el tendero; la central solo la mira para decidir.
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

    /** Todos los deudores del fiado, de a 25 por página y el que más debe primero. */
    public static function deudores(int $negocio): LengthAwarePaginator
    {
        $pagina = DB::table('v_store_credit_balances as b')
            ->leftJoin('users as u', 'u.id', '=', 'b.user_id')
            ->where('b.business_id', $negocio)
            ->where('b.balance', '>', 0)
            ->orderByDesc('b.balance')->orderBy('b.user_id')
            ->paginate(25, ['u.name', 'u.phone', 'b.balance', 'b.credit_limit', 'b.available']);

        $pagina->getCollection()->transform(fn ($r) => [
            'name' => $r->name ?? 'Cliente',
            'phone' => $r->phone,
            'balance' => (float) $r->balance,
            'credit_limit' => (float) $r->credit_limit,
            'available' => (float) $r->available,
        ]);

        return $pagina;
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

    // «Entregado» es computado: se filtra en `PedidosComoAntes`, no en `sales.status`; POS va aparte.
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
            // La misma regla de «Cuánto te queda»: admin y tendero ven la misma comisión.
            'comision_plataforma' => round(VentasDelNegocio::comision($negocio, $desde, $hasta), 2),
            // Solo de referencia: es la tasa de hoy, no la que pagó cada pedido.
            'tasa_comision' => $tasa,
        ];
    }
}
