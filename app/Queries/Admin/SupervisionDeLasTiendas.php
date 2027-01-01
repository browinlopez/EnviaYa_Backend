<?php

declare(strict_types=1);

namespace App\Queries\Admin;

use App\Services\Ventas\CajaAutomatica;
use App\Support\UnidadDeVenta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Lo que el admin mira de todas las tiendas a la vez: inventario y caja, solo para consultar.
final class SupervisionDeLasTiendas
{
    /** @return list<array<string, mixed>> una fila por tienda que lleva inventario o lo tiene activado */
    public function inventario(): array
    {
        $hoy = now('America/Bogota')->toDateString();

        $filas = DB::table('businesses as b')
            ->leftJoin('business_inventory_settings as s', 's.business_id', '=', 'b.id')
            ->select('b.id', 'b.name', 's.low_stock_alerts', 's.expiry_alerts', 's.expiry_days', 's.purchases')
            ->selectRaw('(SELECT count(*) FROM inventory_stocks st JOIN business_products bp ON bp.id = st.business_product_id'
                .' WHERE bp.business_id = b.id) as con_saldo')
            ->selectRaw('(SELECT count(*) FROM inventory_stocks st JOIN business_products bp ON bp.id = st.business_product_id'
                .' WHERE bp.business_id = b.id AND st.on_hand < 0) as negativos')
            ->selectRaw('(SELECT count(*) FROM inventory_batches ib JOIN business_products bp ON bp.id = ib.business_product_id'
                .' WHERE bp.business_id = b.id AND ib.expiration_date BETWEEN ?::date AND ?::date + coalesce(s.expiry_days, 30))'
                .' as por_vencer', [$hoy, $hoy])
            ->selectRaw('(SELECT count(*) FROM inventory_transfers t WHERE (t.from_business_id = b.id OR t.to_business_id = b.id)'
                ." AND t.status = 'enviado') as traslados_en_camino")
            ->selectRaw("(SELECT max(c.approved_at) FROM inventory_counts c WHERE c.business_id = b.id AND c.status = 'approved')"
                .' as ultimo_conteo')
            ->orderBy('b.name')
            ->get();

        return $filas->filter(fn ($f) => (int) $f->con_saldo > 0 || $f->low_stock_alerts || $f->expiry_alerts || $f->purchases)
            ->map(fn ($f) => [
                'business_id' => (int) $f->id, 'name' => $f->name,
                'activado' => [
                    'se_esta_acabando' => (bool) $f->low_stock_alerts, 'por_vencer' => (bool) $f->expiry_alerts,
                    'compras' => (bool) $f->purchases,
                ],
                'con_saldo' => (int) $f->con_saldo, 'negativos' => (int) $f->negativos, 'por_vencer' => (int) $f->por_vencer,
                'traslados_en_camino' => (int) $f->traslados_en_camino,
                'ultimo_conteo' => $f->ultimo_conteo ? Carbon::parse($f->ultimo_conteo)->toIso8601String() : null,
            ])->values()->all();
    }

    // Con la regla de #236 el stock no frena nada: el saldo negativo es la alarma que queda.
    /** @return list<array<string, mixed>> */
    public function negativos(?int $negocioId = null): array
    {
        return DB::table('inventory_stocks as st')
            ->join('business_products as bp', 'bp.id', '=', 'st.business_product_id')
            ->join('products as p', 'p.id', '=', 'bp.product_id')
            ->join('businesses as b', 'b.id', '=', 'bp.business_id')
            ->where('st.on_hand', '<', 0)
            ->when($negocioId, fn ($q) => $q->where('bp.business_id', $negocioId))
            ->orderBy('st.on_hand')->limit(500)
            ->get(['b.id as business_id', 'b.name as negocio', 'p.id as products_id', 'p.name', 'st.on_hand',
                'st.updated_at', 'bp.display_unit'])
            ->map(fn ($f) => [
                'business_id' => (int) $f->business_id, 'negocio' => $f->negocio, 'products_id' => (int) $f->products_id,
                'name' => $f->name, 'saldo' => round((float) $f->on_hand / UnidadDeVenta::factor($f->display_unit), 3),
                'desde' => Carbon::parse($f->updated_at)->toIso8601String(),
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    public function traslados(?string $estado = null, ?int $negocioId = null): array
    {
        return DB::table('inventory_transfers as t')
            ->join('businesses as o', 'o.id', '=', 't.from_business_id')
            ->join('businesses as d', 'd.id', '=', 't.to_business_id')
            ->when($estado, fn ($q) => $q->where('t.status', $estado))
            ->when($negocioId, fn ($q) => $q->where(fn ($w) => $w->where('t.from_business_id', $negocioId)
                ->orWhere('t.to_business_id', $negocioId)))
            ->orderByDesc('t.id')->limit(300)
            ->get(['t.id', 't.status', 't.created_at', 't.received_at', 'o.id as origen_id', 'o.name as origen',
                'd.id as destino_id', 'd.name as destino'])
            ->map(function ($t) {
                $lineas = DB::table('inventory_transfer_items')->where('transfer_id', $t->id)
                    ->selectRaw('count(*) as n, coalesce(sum(quantity * coalesce(unit_cost, 0)), 0) as costo')
                    ->selectRaw('bool_or(received_quantity IS NOT NULL AND received_quantity < quantity) as faltante')
                    ->first();

                return [
                    'id' => (int) $t->id, 'status' => $t->status,
                    'origen' => ['id' => (int) $t->origen_id, 'name' => $t->origen],
                    'destino' => ['id' => (int) $t->destino_id, 'name' => $t->destino],
                    'productos' => (int) ($lineas->n ?? 0), 'costo_total' => round((float) ($lineas->costo ?? 0), 2),
                    'con_faltante' => (bool) ($lineas->faltante ?? false),
                    'created_at' => Carbon::parse($t->created_at)->toIso8601String(),
                    'received_at' => $t->received_at ? Carbon::parse($t->received_at)->toIso8601String() : null,
                ];
            })->all();
    }

    // Sesiones del Mostrador; la que sigue abierta de un día anterior es la que hay que mirar.
    /** @return list<array<string, mixed>> */
    public function sesionesDeCaja(?int $negocioId = null, bool $soloAbiertas = false): array
    {
        $hoy = now('America/Bogota')->startOfDay();

        return DB::table('cash_register_sessions as s')
            ->join('cash_registers as r', 'r.id', '=', 's.cash_register_id')
            ->join('businesses as b', 'b.id', '=', 's.business_id')
            ->leftJoin('users as ua', 'ua.id', '=', 's.opened_by')
            ->leftJoin('users as uc', 'uc.id', '=', 's.closed_by')
            ->leftJoin('cash_register_closures as c', 'c.cash_register_session_id', '=', 's.id')
            ->when($negocioId, fn ($q) => $q->where('s.business_id', $negocioId))
            ->when($soloAbiertas, fn ($q) => $q->whereNull('s.closed_at'))
            ->orderByDesc('s.id')->limit(300)
            ->get(['s.id', 'b.id as business_id', 'b.name as negocio', 'r.name as caja', 'ua.name as abrio',
                'uc.name as cerro', 's.opening_amount', 's.opened_at', 's.closed_at', 'c.expected_amount', 'c.counted_amount',
                'c.notes as nota_del_cierre'])
            ->map(function ($s) use ($hoy) {
                // La que se cerró sola al abrir el turno siguiente nadie la contó: su «contado» es lo esperado.
                $sola = $s->nota_del_cierre === CajaAutomatica::NOTA_SIN_ARQUEO;
                $contada = $s->expected_amount !== null && ! $sola;

                return [
                    'id' => (int) $s->id, 'business_id' => (int) $s->business_id, 'negocio' => $s->negocio, 'caja' => $s->caja,
                    'abrio' => $s->abrio, 'cerro' => $sola ? null : $s->cerro, 'base' => round((float) $s->opening_amount, 2),
                    'opened_at' => Carbon::parse($s->opened_at)->toIso8601String(),
                    'closed_at' => $s->closed_at ? Carbon::parse($s->closed_at)->toIso8601String() : null,
                    'esperado' => $s->expected_amount === null ? null : round((float) $s->expected_amount, 2),
                    'contado' => $contada ? round((float) $s->counted_amount, 2) : null,
                    'diferencia' => $contada ? round((float) $s->counted_amount - (float) $s->expected_amount, 2) : null,
                    'cerrada_sola' => $sola,
                    'abierta_de_otro_dia' => $s->closed_at === null && Carbon::parse($s->opened_at)->lt($hoy),
                ];
            })->all();
    }
}
