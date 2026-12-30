<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Operacion\Payout;
use App\Models\Operacion\Settlement;
use App\Models\Operacion\SettlementAdjustment;
use App\Models\Order\DescuentoDeLaVenta;
use App\Services\Devoluciones\CuentaDeLaDevolucion;
use App\Services\Devoluciones\SaldoAFavor;
use App\Support\RangoDeFechas;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Los cortes de VeciPa'Ya vistos por la tienda: las cifras salen de Settlement, como en el panel.
class CortesDeLaTienda
{
    public const ESTADOS = [
        'por_pagar' => 'Por pagar',
        'pagado' => 'Pagado',
        'en_rojo' => 'En rojo: le debes a VeciPa\'Ya',
    ];

    /**
     * @param  array{0: Carbon, 1: Carbon}|null  $rango
     * @return array{data: list<array<string, mixed>>, total: int, pagina: int, por_pagina: int}
     */
    public static function de(int $negocioId, ?array $rango, int $pagina, int $porPagina): array
    {
        $base = RangoDeFechas::cruzar(self::suyos($negocioId), $rango, 'settlements.period_start', 'settlements.period_end');

        $cortes = (clone $base)->conCuentas()->with('payouts')
            ->orderByDesc('settlements.period_end')->orderByDesc('settlements.id')
            ->forPage($pagina, $porPagina)->get();
        $bold = self::comisionBold($cortes->pluck('id')->all());
        $tardias = self::devolucionesTardias($cortes->pluck('id')->all());
        $comisiones = self::comisiones($cortes->pluck('id')->all());
        $conSaldo = self::conSaldo($cortes->pluck('id')->all());
        $boldTienda = self::boldDeDevolucionesDeLaTienda($cortes->pluck('id')->all());

        return [
            'data' => $cortes->map(fn (Settlement $c) => [...self::fila($c, $bold[$c->id] ?? 0.0, $tardias[$c->id] ?? 0.0,
                $comisiones[$c->id] ?? self::SIN_COMISION), 'con_saldo' => $conSaldo[$c->id] ?? 0.0,
                'bold_devoluciones_tienda' => $boldTienda[$c->id] ?? 0.0])->values()->all(),
            'total' => (clone $base)->count(),
            'pagina' => $pagina,
            'por_pagina' => $porPagina,
        ];
    }

    /** @return array<string, mixed>|null */
    public static function uno(int $negocioId, int $id): ?array
    {
        $corte = self::suyos($negocioId)->conCuentas()->with(['payouts', 'items', 'adjustments'])->find($id);

        if (! $corte instanceof Settlement) {
            return null;
        }

        $fila = self::fila($corte, self::comisionBold([$corte->id])[$corte->id] ?? 0.0,
            self::devolucionesTardias([$corte->id])[$corte->id] ?? 0.0, self::comisiones([$corte->id])[$corte->id] ?? self::SIN_COMISION);
        $fila['con_saldo'] = self::conSaldo([$corte->id])[$corte->id] ?? 0.0;
        $fila['bold_devoluciones_tienda'] = self::boldDeDevolucionesDeLaTienda([$corte->id])[$corte->id] ?? 0.0;
        $fila['ajustes_detalle'] = $corte->adjustments->whereNull('voided_at')->map(fn (SettlementAdjustment $a) => [
            'monto' => round((float) $a->amount, 2),
            'motivo' => $a->reason,
            'fecha' => $a->created_at?->toIso8601String(),
        ])->values()->all();
        $fila['pedidos'] = array_map(fn (array $i) => [
            'pedido_id' => (int) $i['order_id'],
            'fecha' => $i['fecha'],
            'canal' => $i['canal'],
            'entrega' => $i['entrega'],
            'medio' => $i['medio'],
            'pagado_con_saldo' => $i['pagado_con_saldo'],
            'vendido' => round((float) $i['gross'], 2),
            'descuento' => round((float) $i['discount'], 2),
            'fiado' => round((float) $i['credit'], 2),
            'comision_veci' => $i['comision'],
            'devuelto' => $i['devuelto'],
            'neto' => round((float) $i['net'], 2),
        ], PedidosDelCorte::de($corte->items->toArray()));

        return $fila;
    }

    // Solo los de su tienda y ya aprobados: un borrador todavía lo está revisando VeciPa'Ya.
    /** @return Builder<Settlement> */
    private static function suyos(int $negocioId): Builder
    {
        return Settlement::query()->where('settlements.type', 'business')
            ->where('settlements.business_id', $negocioId)->where('settlements.status', 'approved');
    }

    /** @return array<string, mixed> */
    /** @param array{devuelta: float, porcentaje: float|null} $comision */
    private static function fila(Settlement $corte, float $bold, float $tardias, array $comision): array
    {
        $c = $corte->toArray();
        $estado = match (true) {
            (float) $corte->net_payable < 0 => 'en_rojo',
            $corte->pendiente() <= 0 => 'pagado',
            default => 'por_pagar',
        };

        return [
            'id' => $corte->id,
            'periodo' => ['desde' => $c['period_start'], 'hasta' => $c['period_end']],
            'estado' => $estado,
            'estado_texto' => self::ESTADOS[$estado],
            'pedidos_count' => $c['orders_count'],
            'vendido' => round((float) $c['gross'], 2),
            'descuentos' => round((float) $c['discounts'], 2),
            'fiado' => round((float) $c['credit_sales'], 2),
            // Neta: lo cobrado menos `comision_devuelta`; las dos suman la comisión de los pedidos del corte.
            'comision_veci' => round((float) $c['platform_fee'], 2),
            'comision_devuelta' => $comision['devuelta'],
            'comision_porcentaje' => $comision['porcentaje'],
            // Decisión del dueño (2026-12-23): Bold lo paga VeciPa'Ya; se muestra para que se entienda.
            'comision_bold' => round($bold, 2),
            'comision_bold_la_paga_veci' => true,
            'ajustes' => round((float) $c['adjustments_total'], 2),
            'devoluciones' => round((float) $c['returns_total'], 2),
            // Ya va en `ajustes` y en `devoluciones`: el panel la resta de uno para no contarla dos veces.
            'devoluciones_tardias' => round($tardias, 2),
            'en_mostrador' => round((float) $c['counter_cash'], 2),
            'cobrado_en_tienda' => round((float) $c['cobrado_en_tienda'], 2),
            'arrastre' => round((float) $c['carried_in'], 2),
            'neto' => round((float) $c['net_payable'], 2),
            'pagado' => round((float) $c['paid'], 2),
            'pendiente' => round((float) $c['outstanding'], 2),
            'aprobado_en' => $c['approved_at'],
            'consignaciones' => $corte->payouts->where('status', 'paid')->map(fn (Payout $p) => [
                'monto' => round((float) $p->amount, 2),
                'fecha' => $p->paid_at ? Carbon::parse($p->paid_at)->toIso8601String() : null,
                'canal' => array_search($p->provider, Settlement::CANALES_DE_GIRO, true) ?: $p->provider,
                'comprobante' => $p->provider_reference,
            ])->values()->all(),
            // Hoy no se guarda una factura por la comisión: el campo queda para cuando exista.
            'factura' => null,
        ];
    }

    public const SIN_COMISION = ['devuelta' => 0.0, 'porcentaje' => null];

    // Lo devuelto de comisión con sus pedidos en el mismo corte y el porcentaje que congelaron.
    /**
     * @param  list<int>  $cortes
     * @return array<int, array{devuelta: float, porcentaje: float|null}>
     */
    private static function comisiones(array $cortes): array
    {
        if ($cortes === []) {
            return [];
        }

        // Lo tardío no entra: su comisión ya va dentro del ajuste de `devoluciones_tardias`.
        $devuelta = DB::table('returns as r')->join('settlement_items as si', fn ($j) => $j->on('si.sale_id', '=', 'r.sale_id')
            ->on('si.settlement_id', '=', 'r.settlement_id'))
            ->whereIn('r.settlement_id', $cortes)->groupBy('r.settlement_id')
            ->selectRaw('r.settlement_id, SUM(r.platform_fee_back) as total')->pluck('total', 'settlement_id');
        // Como el Cierre: comisión sobre lo vendido sin el descuento de la tienda, a un decimal.
        $porcentajes = DB::table('settlement_items as si')->join('sales', 'sales.id', '=', 'si.sale_id')
            ->whereIn('si.settlement_id', $cortes)->where('si.settlement_type', 'business')
            ->whereRaw('sales.subtotal - '.DescuentoDeLaVenta::DE_LA_TIENDA_SQL.' > 0')
            ->selectRaw('si.settlement_id, ROUND(sales.platform_fee / (sales.subtotal - '.DescuentoDeLaVenta::DE_LA_TIENDA_SQL.') * 100, 1) as pct')
            ->get()->groupBy('settlement_id');

        $todo = [];
        foreach ($cortes as $id) {
            $distintos = ($porcentajes[$id] ?? collect())->pluck('pct')->map(fn ($p) => (float) $p)->unique()->values();
            $todo[$id] = [
                'devuelta' => round((float) ($devuelta[$id] ?? 0), 2),
                'porcentaje' => $distintos->count() === 1 ? (float) $distintos[0] : null,
            ];
        }

        return $todo;
    }

    // Lo pagado con saldo a favor en los pedidos del corte: la tienda ya lo tenía y no se le paga.
    /**
     * @param  list<int>  $cortes
     * @return array<int, float>
     */
    private static function conSaldo(array $cortes): array
    {
        if ($cortes === []) {
            return [];
        }

        return DB::table('settlement_items as si')->whereIn('si.settlement_id', $cortes)->where('si.settlement_type', 'business')
            ->groupBy('si.settlement_id')
            ->selectRaw('si.settlement_id, COALESCE(SUM('.SaldoAFavor::pagadoSql('si.sale_id').'), 0) as total')
            ->pluck('total', 'settlement_id')->map(fn ($t) => round((float) $t, 2))->all();
    }

    // Lo descontado por devoluciones que llegaron después del corte de su pedido, en positivo.
    /**
     * @param  list<int>  $cortes
     * @return array<int, float>
     */
    private static function devolucionesTardias(array $cortes): array
    {
        if ($cortes === []) {
            return [];
        }

        return DB::table('settlement_adjustments')->whereIn('settlement_id', $cortes)->whereNotNull('return_id')
            ->whereNull('voided_at')->groupBy('settlement_id')
            ->selectRaw('settlement_id, -SUM(amount) as total')->pluck('total', 'settlement_id')
            ->map(fn ($t) => round((float) $t, 2))->all();
    }

    /**
     * @param  list<int>  $cortes
     * @return array<int, float>
     */
    private static function comisionBold(array $cortes): array
    {
        if ($cortes === []) {
            return [];
        }

        return DB::table('settlement_items as si')
            ->join('payments as p', 'p.sale_id', '=', 'si.sale_id')
            ->whereIn('si.settlement_id', $cortes)->where('p.status', 'succeeded')
            ->groupBy('si.settlement_id')
            ->selectRaw('si.settlement_id, COALESCE(SUM(p.gateway_fee), 0) as bold')
            ->pluck('bold', 'settlement_id')->map(fn ($v) => (float) $v)->all();
    }

    // La de Bold que paga la tienda (devolución por su culpa): ya va en devoluciones, se dice aparte.
    /**
     * @param  list<int>  $cortes
     * @return array<int, float>
     */
    private static function boldDeDevolucionesDeLaTienda(array $cortes): array
    {
        if ($cortes === []) {
            return [];
        }

        return DB::table('returns')->whereIn('settlement_id', $cortes)->where('gateway_fee_payer', 'store')
            ->whereIn('status', CuentaDeLaDevolucion::HECHAS)->groupBy('settlement_id')
            ->selectRaw('settlement_id, COALESCE(SUM(gateway_fee), 0) as bold')
            ->pluck('bold', 'settlement_id')->map(fn ($v) => round((float) $v, 2))->all();
    }
}
