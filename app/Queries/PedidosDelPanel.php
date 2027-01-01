<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Services\CreditoDeTienda;
use App\Services\PagoEnLinea;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

// Pedidos y flota del panel interno sobre la V3, con las columnas de `orderssales` (ADR-005 §1).
class PedidosDelPanel
{
    // Correlaciona con el alias `o` de la consulta externa: ¿el pedido tiene un pago cobrado?
    /** @param  Builder  $q */
    public function pagoAprobado($q): Builder
    {
        return $q->select(DB::raw(1))
            ->from('payments as pg')
            ->whereColumn('pg.sale_id', 'o.orderSales_id')
            ->whereIn('pg.status', Payment::COBRADOS);
    }

    // Los pedidos de antes más lo que la lista del panel leía de `orderssales` y del último pago.
    public static function pedidos(string $alias = 'o'): Builder
    {
        $porPesar = "EXISTS (SELECT 1 FROM sale_items si WHERE si.sale_id = sales.id AND si.requested_by_unit = 'cantidad'";
        $consulta = PedidosComoAntes::consulta()
            // La forma de pago real (`Payment::vigenteSql`): un QR de la puerta sin pagar no la cambia.
            ->leftJoin('payments as pu', fn (JoinClause $j) => $j->on('pu.sale_id', '=', 'sales.id')
                ->whereRaw('pu.id = '.Payment::vigenteSql('sales.id')))
            ->addSelect([
                'sales.created_at', 'pu.payment_method_id as methods_id', 'pu.payment_form_id as forms_id',
                'pu.cash_tendered', DB::raw('COALESCE(ua.address, sa.address_line) as address'),
                // El buscador compara texto: el número del pedido se busca como texto.
                DB::raw('sales.id::text as pedido_texto'),
                DB::raw("(sales.fulfillment_type = 'pickup')::int as pickup"),
                DB::raw('(CASE WHEN pu.payment_method_id = '.CreditoDeTienda::METODO." THEN 'store_credit'"
                    ." WHEN pu.status = 'succeeded' THEN 'paid' WHEN pu.status = 'failed' THEN 'rejected'"
                    .' WHEN pu.payment_intent_id IS NOT NULL OR pu.payment_method_id = '.PagoEnLinea::DATAFONO
                    ." THEN 'pending_online' ELSE 'pending_cash' END) as payment_state"),
                DB::raw("(CASE WHEN NOT {$porPesar}) THEN ".OrdersSales::SIN_PESAJE
                    ." WHEN {$porPesar} AND si.weighed_at IS NULL) THEN ".OrdersSales::POR_PESAR
                    .' ELSE '.OrdersSales::PESADO.' END) as weighing_state'),
                DB::raw("(CASE WHEN {$porPesar} AND si.weighed_at IS NULL) THEN NULL ELSE (SELECT MAX(si.weighed_at)"
                    ." FROM sale_items si WHERE si.sale_id = sales.id AND si.requested_by_unit = 'cantidad') END) as weighed_at"),
            ]);

        return DB::query()->fromSub($consulta, $alias);
    }

    public function ordenesBase(): Builder
    {
        return self::pedidos()
            ->leftJoin('buyers as by', 'by.id', '=', 'o.buyer_id')
            ->leftJoin('users as bu', 'bu.id', '=', 'by.user_id')
            ->leftJoin('businesses as b', 'b.id', '=', 'o.busines_id')
            ->leftJoin('couriers as d', 'd.id', '=', 'o.domiciliary_id')
            ->leftJoin('users as du', 'du.id', '=', 'd.user_id')
            ->select([
                'o.orderSales_id', 'o.state', 'o.payment_state', 'o.total', 'o.subtotal',
                'o.domicilio', 'o.domiciliary_fee', 'o.sale_date', 'o.created_at',
                'o.delivery_date', 'o.dispatched_at', 'o.pickup', 'o.methods_id', 'o.forms_id',
                'o.cash_tendered', 'o.weighing_state', 'o.weighed_at',
                'bu.name as buyer_name', 'bu.phone as buyer_phone',
                'b.id as busines_id', 'b.name as business_name',
                'o.domiciliary_id', 'du.name as domiciliary_name',
                'o.address',
            ])
            // Pagado es cobrado completo: con saldo a favor y el resto en efectivo, falta ese efectivo.
            ->selectRaw(
                '(SELECT COALESCE(SUM(pg.amount), 0) FROM payments pg WHERE pg.sale_id = o."orderSales_id"'
                .' AND pg.status IN ('.implode(', ', array_fill(0, count(Payment::COBRADOS), '?')).')) as cobrado',
                Payment::COBRADOS,
            )
            ->selectRaw(
                '(EXISTS (SELECT 1 FROM payments pg WHERE pg.sale_id = o."orderSales_id"'
                .' AND pg.status IN ('.implode(', ', array_fill(0, count(Payment::COBRADOS), '?')).')'
                .' HAVING SUM(pg.amount) >= o.total - 0.5))::int as paid',
                Payment::COBRADOS,
            )
            // La tarjeta del tablero resume «2 productos · Queso y 1 más», igual que la app del tendero.
            ->selectRaw('(SELECT COUNT(*) FROM sale_items si WHERE si.sale_id = o."orderSales_id") as items_count')
            ->selectRaw('(SELECT si.product_name FROM sale_items si WHERE si.sale_id = o."orderSales_id" ORDER BY si.id LIMIT 1) as first_item');
    }

    /**
     * @param  array{0: Carbon, 1: Carbon}|null  $rango  entregas y ganancias de esos días
     * @return Collection<int, stdClass>
     */
    public function resumenDomiciliarios(?int $negocioId = null, ?array $rango = null): Collection
    {
        $activos = implode(', ', OrdersSales::ACTIVOS);
        // El periodo toca lo entregado y lo ganado; lo que va en camino se cuenta siempre.
        $entregado = OrdersSales::ENTREGADO.($rango ? ' AND COALESCE(o.delivery_date, o.sale_date) >= ?'
            .' AND COALESCE(o.delivery_date, o.sale_date) < ?' : '');
        $ligados = $rango ? [$rango[0], $rango[1]->copy()->addDay()->startOfDay()] : [];
        // Agregados en una pasada aparte: unir pedidos y tiendas multiplicaba las ganancias.
        $deOrdenes = PedidosComoAntes::tabla('o')
            ->whereNotNull('o.domiciliary_id')
            ->groupBy('o.domiciliary_id')
            ->select('o.domiciliary_id')
            ->selectRaw("COUNT(*) FILTER (WHERE o.state = {$entregado}) as deliveries", $ligados)
            ->selectRaw("COUNT(*) FILTER (WHERE o.state IN ({$activos})) as active_deliveries")
            ->selectRaw("COALESCE(SUM(o.domiciliary_fee) FILTER (WHERE o.state = {$entregado}), 0) as earnings", $ligados);

        // Quitar de la tienda deja el vínculo en 0 (ADR-007 hecho 12): solo cuentan los activos.
        $tiendas = DB::table('business_couriers as bd')
            ->join('businesses as b2', 'b2.id', '=', 'bd.business_id')
            ->where('bd.status', 1)
            ->groupBy('bd.courier_id')
            ->select('bd.courier_id')
            ->selectRaw('COUNT(*) as businesses_count')
            ->selectRaw("STRING_AGG(b2.name, '|' ORDER BY b2.name) as businesses_names");

        return DB::table('couriers as d')
            ->leftJoin('users as u', 'u.id', '=', 'd.user_id')
            ->leftJoinSub($deOrdenes, 'ag', 'ag.domiciliary_id', '=', 'd.id')
            ->leftJoinSub($tiendas, 'bt', 'bt.courier_id', '=', 'd.id')
            ->when($negocioId, fn ($q) => $q->whereExists(
                fn ($sub) => $sub->from('business_couriers as bd')
                    ->whereColumn('bd.courier_id', 'd.id')
                    ->where('bd.business_id', $negocioId)
                    ->where('bd.status', 1)
                    ->selectRaw('1'),
            ))
            ->orderBy('u.name')
            ->select([
                'd.id as domiciliary_id', 'd.user_id', 'd.document', 'd.qualification', 'd.status as state',
                'd.contract_media_id', 'd.contract_signed_at', 'd.contract_city',
                'u.name', 'u.email', 'u.phone',
                // `available` es el turno de hoy; `account_active`, el acceso a la app.
                'u.status as account_active', 'u.created_at',
            ])
            ->selectRaw('(CASE WHEN d.is_available THEN 1 ELSE 0 END) as available')
            ->selectRaw('COALESCE(ag.deliveries, 0) as deliveries')
            ->selectRaw('COALESCE(ag.active_deliveries, 0) as active_deliveries')
            ->selectRaw('COALESCE(ag.earnings, 0) as earnings')
            ->selectRaw('COALESCE(bt.businesses_count, 0) as businesses_count')
            ->addSelect('bt.businesses_names')
            ->get();
    }
}
