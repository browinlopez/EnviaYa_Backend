<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Operacion\StoreCreditMovement;
use App\Models\Order\DescuentoDeLaVenta;
use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Services\CreditoDeTienda;
use App\Services\Devoluciones\SaldoAFavor;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// Lo vendido de una tienda: la app y el chat entregados, más el mostrador (canal `pos`).
final class VentasDelNegocio
{
    // `bank_transfer`: el mostrador ya no la acepta, pero las ventas viejas se siguen sumando.
    public const TRANSFERENCIA = 4;

    // Lo de la tienda: productos menos el descuento que ella paga; el domicilio no es venta suya.
    public const IMPORTE_APP = 'sales.subtotal - '.DescuentoDeLaVenta::DE_LA_TIENDA_SQL;

    // El programado cuenta el día para el que se programó, como el tablero; lo demás, cuando se pidió.
    public const DIA_DE_LA_PLATA_SQL = "COALESCE((SELECT fx.scheduled_at FROM sale_fulfillments fx WHERE fx.sale_id = sales.id
        AND sales.fulfillment_type IN ('delivery', 'pickup') ORDER BY fx.id DESC LIMIT 1), sales.created_at)";

    /** @return EloquentBuilder<OrdersSales> */
    public static function pedidosDeLaApp(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): EloquentBuilder
    {
        return OrdersSales::query()
            ->where('sales.business_id', $negocio)
            ->confirmados()
            ->where('sales.status', 'completed')
            ->whereRaw('('.self::DIA_DE_LA_PLATA_SQL.') BETWEEN ? AND ?', [$desde, $hasta]);
    }

    // El mostrador: ventas `pos` completadas, con el medio de su pago como `forma_de_pago` de antes.
    public static function delMostrador(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): Builder
    {
        return DB::table('sales')
            ->where('sales.business_id', $negocio)
            ->where('sales.channel', 'pos')
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$desde, $hasta]);
    }

    // Decisión del dueño (2026-12-30): lo fiado es venta pero no ingreso; entra cuando se abona.
    /**
     * @template T of Builder|EloquentBuilder<OrdersSales>
     *
     * @param  T  $q
     * @return T
     */
    public static function sinFiado(Builder|EloquentBuilder $q): Builder|EloquentBuilder
    {
        return $q->whereRaw('NOT EXISTS (SELECT 1 FROM payments pf WHERE pf.id = '.Payment::vigenteSql('sales.id')
            .' AND pf.payment_method_id = ?)', [CreditoDeTienda::METODO]);
    }

    // Los abonos al fiado, con `abono` en positivo: son ingreso el día en que el cliente paga.
    public static function abonos(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): Builder
    {
        return DB::table('store_credit_movements as m')
            ->join('store_credits as sc', 'sc.id', '=', 'm.store_credit_id')
            ->where('sc.business_id', $negocio)
            ->where('m.type', StoreCreditMovement::ABONO)
            ->whereBetween('m.created_at', [$desde, $hasta])
            ->selectRaw('m.created_at, -m.amount as abono');
    }

    public static function abonado(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): float
    {
        return round(-1 * (float) self::abonos($negocio, $desde, $hasta)->sum('m.amount'), 2);
    }

    // La congelada al vender: cambiar la tasa después no reescribe lo que ya se cobró.
    public static function comision(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): float
    {
        $app = self::pedidosDeLaApp($negocio, $desde, $hasta)->withoutEagerLoads()->toBase()
            ->sum('sales.platform_fee');

        // Del mostrador, el 1,5 % del QR; la comisión de Bold la paga VeciPa'Ya (decisión del 2026-12-23).
        $qr = self::delMostrador($negocio, $desde, $hasta)->sum('sales.platform_fee');

        return (float) $app + (float) $qr;
    }

    /** @return array{ventas: float, ventas_app: float, ventas_mostrador: float, cuantas: int, cuantas_app: int, cuantas_mostrador: int, ticket_promedio: float} */
    public static function entre(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): array
    {
        $app = self::pedidosDeLaApp($negocio, $desde, $hasta)
            ->withoutEagerLoads()
            ->selectRaw('COUNT(*) as n, COALESCE(SUM('.self::IMPORTE_APP.'), 0) as importe')
            ->toBase()
            ->first();

        $mostrador = self::delMostrador($negocio, $desde, $hasta)
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(sales.total), 0) as importe')
            ->first();

        $ventasApp = round((float) ($app->importe ?? 0), 2);
        $ventasMostrador = round((float) ($mostrador->importe ?? 0), 2);
        $cuantasApp = (int) ($app->n ?? 0);
        $cuantasMostrador = (int) ($mostrador->n ?? 0);
        $cuantas = $cuantasApp + $cuantasMostrador;
        $ventas = round($ventasApp + $ventasMostrador, 2);

        return [
            'ventas' => $ventas,
            'ventas_app' => $ventasApp,
            'ventas_mostrador' => $ventasMostrador,
            'cuantas' => $cuantas,
            'cuantas_app' => $cuantasApp,
            'cuantas_mostrador' => $cuantasMostrador,
            'ticket_promedio' => $cuantas ? round($ventas / $cuantas, 2) : 0.0,
        ];
    }

    // El bono de bienvenida: lo pone VeciPa'Ya y a la tienda se le paga igual.
    public const BONO_SQL = "COALESCE((SELECT SUM(d.amount) FROM sale_discounts d WHERE d.sale_id = sales.id AND d.type = 'welcome'), 0)";

    // Cupones que no paga la tienda (de VeciPa'Ya o de una marca): también se le reponen.
    public const OTROS_DE_VECIPAYA_SQL = "COALESCE((SELECT SUM(d.amount) FROM sale_discounts d WHERE d.sale_id = sales.id AND d.type <> 'welcome' AND d.funding_source IN ('platform', 'advertiser')), 0)";

    // Cuadra con `entre()`: ventas = pagado por clientes (sin domicilio) + bono + otros de VeciPa'Ya.
    /** @return array{ventas: float, pagado_por_clientes: float, puso_vecipaya: float, bono_bienvenida: float, otros_de_vecipaya: float, promociones_tienda: float, pedidos_con_bono: int, formas_de_pago: array{efectivo: float, en_linea: float, fiado: float, saldo_a_favor: float, mostrador_efectivo: float, mostrador_qr: float}} */
    public static function desglose(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): array
    {
        // La forma con que de verdad se pagó: la misma fuente que el tablero y la app.
        $forma = 'CASE WHEN pv.payment_method_id = 1 THEN \'efectivo\' WHEN pv.payment_method_id = '
            .CreditoDeTienda::METODO." THEN 'fiado' WHEN pv.payment_method_id = ".SaldoAFavor::METODO
            ." THEN 'saldo_a_favor' ELSE 'en_linea' END";
        $clientes = 'sales.subtotal - '.DescuentoDeLaVenta::DE_LA_TIENDA_SQL.' - '.self::BONO_SQL.' - '.self::OTROS_DE_VECIPAYA_SQL;

        $app = self::pedidosDeLaApp($negocio, $desde, $hasta)->withoutEagerLoads()->toBase()
            ->leftJoin('payments as pv', 'pv.id', '=', DB::raw(Payment::vigenteSql('sales.id')))
            ->selectRaw("{$forma} as forma")
            ->selectRaw("COALESCE(SUM({$clientes}), 0) as clientes")
            // Lo que el saldo a favor pagó de los productos sale del medio con que se pagó el resto.
            ->selectRaw('COALESCE(SUM(LEAST('.SaldoAFavor::pagadoSql('sales.id').", {$clientes})), 0) as con_saldo")
            ->selectRaw('COALESCE(SUM('.self::BONO_SQL.'), 0) as bono')
            ->selectRaw('COALESCE(SUM('.self::OTROS_DE_VECIPAYA_SQL.'), 0) as otros')
            ->selectRaw('COALESCE(SUM('.DescuentoDeLaVenta::DE_LA_TIENDA_SQL.'), 0) as promos')
            ->selectRaw('COUNT(*) FILTER (WHERE '.self::BONO_SQL.' > 0) as con_bono')
            ->groupBy(DB::raw($forma))
            ->get();

        // En el mostrador se paga en efectivo, con QR o por transferencia; no hay bono ni comisión.
        $mostrador = self::delMostrador($negocio, $desde, $hasta)
            ->leftJoin('payments as p', fn ($j) => $j->on('p.sale_id', '=', 'sales.id')->where('p.status', 'succeeded'))
            ->leftJoin('payment_methods as pm', 'pm.id', '=', 'p.payment_method_id')
            ->selectRaw("CASE WHEN pm.code IS NULL OR pm.code = 'cash' THEN 'efectivo' ELSE 'qr' END as forma")
            ->selectRaw('COALESCE(SUM(sales.total), 0) as total')
            ->groupBy(DB::raw("CASE WHEN pm.code IS NULL OR pm.code = 'cash' THEN 'efectivo' ELSE 'qr' END"))
            ->pluck('total', 'forma');
        // Las promociones también se dan en el mostrador: cuentan en «tus promociones».
        $promosMostrador = (float) self::delMostrador($negocio, $desde, $hasta)
            ->sum(DB::raw(DescuentoDeLaVenta::DE_LA_TIENDA_SQL));

        $porForma = $app->mapWithKeys(fn ($f) => [$f->forma => (float) $f->clientes - (float) $f->con_saldo]);
        $formas = [
            'efectivo' => round((float) ($porForma['efectivo'] ?? 0), 2),
            'en_linea' => round((float) ($porForma['en_linea'] ?? 0), 2),
            'fiado' => round((float) ($porForma['fiado'] ?? 0), 2),
            'saldo_a_favor' => round((float) $app->sum('con_saldo'), 2),
            'mostrador_efectivo' => round((float) ($mostrador['efectivo'] ?? 0), 2),
            'mostrador_qr' => round((float) ($mostrador['qr'] ?? 0), 2),
        ];
        $bono = round((float) $app->sum('bono'), 2);
        $otros = round((float) $app->sum('otros'), 2);
        $clientesTotal = round(array_sum($formas), 2);

        return [
            'ventas' => round($clientesTotal + $bono + $otros, 2),
            'pagado_por_clientes' => $clientesTotal,
            'puso_vecipaya' => round($bono + $otros, 2),
            'bono_bienvenida' => $bono,
            'otros_de_vecipaya' => $otros,
            'promociones_tienda' => round((float) $app->sum('promos') + $promosMostrador, 2),
            'pedidos_con_bono' => (int) $app->sum('con_bono'),
            'formas_de_pago' => $formas,
        ];
    }

    public const EN_CURSO = [OrdersSales::PREPARANDO, OrdersSales::EN_CAMINO, OrdersSales::DEVOLVIENDO];

    /** @return array{hoy: int, de_antes: int} */
    public static function enCurso(int $negocio, CarbonInterface $dia): array
    {
        $desde = $dia->copy()->startOfDay();
        $hasta = $dia->copy()->addDay()->startOfDay();
        $base = fn () => OrdersSales::query()->withoutEagerLoads()
            ->where('sales.business_id', $negocio)
            ->confirmados()
            ->enEstado(self::EN_CURSO);

        $hoy = $base()->where(fn ($r) => self::delDia($r, $desde, $hasta))->count();
        $deAntes = $base()->where(fn ($r) => self::antesDelDia($r, $desde))->count();

        return ['hoy' => $hoy, 'de_antes' => $deAntes];
    }

    // De un día anterior con la misma regla que `delDia`: el programado, por su día de entrega.
    /** @param EloquentBuilder<OrdersSales> $r */
    public static function antesDelDia(EloquentBuilder $r, CarbonInterface $desde): EloquentBuilder
    {
        return $r
            ->where(fn ($s) => $s->whereRaw('NOT '.OrdersSales::PROGRAMADO_SQL)->where('sales.created_at', '<', $desde))
            ->orWhere(fn ($s) => $s->whereRaw(OrdersSales::PROGRAMADO_SQL)
                ->whereRaw(OrdersSales::FECHA_DE_ENTREGA_SQL.' < ?', [$desde]));
    }

    // Un programado cuenta el día para el que se programó; los demás, el día en que se pidieron.
    /** @param EloquentBuilder<OrdersSales> $r */
    public static function delDia(EloquentBuilder $r, CarbonInterface $desde, CarbonInterface $hasta): EloquentBuilder
    {
        return $r
            ->where(fn ($s) => $s->whereRaw('NOT '.OrdersSales::PROGRAMADO_SQL)
                ->where('sales.created_at', '>=', $desde)->where('sales.created_at', '<', $hasta))
            ->orWhere(fn ($s) => $s->whereRaw(OrdersSales::PROGRAMADO_SQL)
                ->whereRaw(OrdersSales::FECHA_DE_ENTREGA_SQL.' >= ?', [$desde])
                ->whereRaw(OrdersSales::FECHA_DE_ENTREGA_SQL.' < ?', [$hasta]));
    }

    // Regla del dueño (2026-12-26): el total del día son los aceptados; nuevo y cancelado van aparte.
    public const ACEPTADOS = [OrdersSales::PREPARANDO, OrdersSales::EN_CAMINO, OrdersSales::ENTREGADO, OrdersSales::DEVOLVIENDO];

    /** @return array{total: int, app: int, mostrador: int, cancelados: int} */
    public static function pedidosDelDia(int $negocio, CarbonInterface $dia): array
    {
        return self::pedidosEntre($negocio, $dia->copy()->startOfDay(), $dia->copy()->endOfDay());
    }

    // El tablero por periodo usa la misma regla del día: un rango de días enteros, el último incluido.
    /** @return array{total: int, app: int, mostrador: int, cancelados: int} */
    public static function pedidosEntre(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): array
    {
        $app = OrdersSales::query()->withoutEagerLoads()
            ->where('sales.business_id', $negocio)
            ->confirmados()
            ->enEstado(self::ACEPTADOS)
            ->whereBetween('sales.created_at', [$desde, $hasta])
            ->count();

        $mostrador = self::delMostrador($negocio, $desde, $hasta)->count();
        $cancelados = self::canceladosDelDia($negocio, $desde, $hasta->copy()->startOfDay()->addDay())->count();

        return ['total' => $app + $mostrador, 'app' => $app, 'mostrador' => $mostrador, 'cancelados' => $cancelados];
    }

    // Por el día en que se cancelaron, como el tablero; sin esa fecha (datos viejos), el de creación.
    /** @return EloquentBuilder<OrdersSales> */
    public static function canceladosDelDia(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): EloquentBuilder
    {
        return OrdersSales::query()->withoutEagerLoads()
            ->where('sales.business_id', $negocio)
            ->confirmados()
            ->where('sales.status', 'cancelled')
            ->where(fn ($q) => $q->where(fn ($r) => $r->where('sales.cancelled_at', '>=', $desde)
                ->where('sales.cancelled_at', '<', $hasta))
                ->orWhere(fn ($r) => $r->whereNull('sales.cancelled_at')
                    ->where('sales.created_at', '>=', $desde)->where('sales.created_at', '<', $hasta)));
    }
}
