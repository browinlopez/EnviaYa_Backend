<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Payment\Payment;
use App\Services\CreditoDeTienda;
use App\Services\Devoluciones\CuentaDeLaDevolucion;
use App\Services\Devoluciones\RegistroDeLaDevolucion;
use App\Services\Devoluciones\SaldoAFavor;
use App\Services\PagoEnLinea;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Las cifras de plata de la tienda en un solo sitio: Cierre, Tu plata, Lo que entró e Historial.
/**
 * @phpstan-type Venta object{dia: string, origen: string, forma: string, entrega: string, n: int, devueltas: int, vendido: float, puso: float, saldo: float}&\stdClass
 * @phpstan-type Devuelta object{dia: string, canal: 'app'|'mostrador', ruta: string, monto: float}&\stdClass
 * @phpstan-type Abono object{dia: string, medio: string, monto: float}&\stdClass
 */
final class CifrasDeLaTienda
{
    public const FORMAS = ['efectivo', 'digital', 'fiado'];

    private const ZONA = 'America/Bogota';

    // El medio del abono en el orden en que se muestra; `sin_dato` son los de antes sin medio.
    public const MEDIOS_DEL_ABONO = [
        'efectivo' => 'Efectivo', 'qr' => 'QR', 'datafono' => 'Datáfono', 'transferencia' => 'Transferencia',
        'otro' => 'Otro medio', 'sin_dato' => 'Sin decir cómo',
    ];

    /** @return array<string, mixed> */
    public static function de(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): array
    {
        [$ventas, $devueltas, $abonos] = self::filas($negocio, $desde, $hasta);

        return self::sumar($ventas, $devueltas, $abonos);
    }

    // Las mismas cifras día por día (fecha de Bogotá): la gráfica suma lo mismo que la tarjeta.
    /** @return array<string, array<string, mixed>> */
    public static function porDia(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): array
    {
        [$ventas, $devueltas, $abonos] = self::filas($negocio, $desde, $hasta);
        $dias = [];

        for ($dia = CarbonImmutable::instance($desde)->startOfDay(); $dia->lte($hasta); $dia = $dia->addDay()) {
            $f = $dia->toDateString();
            $dias[$f] = self::sumar($ventas->where('dia', $f), $devueltas->where('dia', $f), $abonos->where('dia', $f));
        }

        return $dias;
    }

    // Lo devuelto de ventas del Mostrador en esos días: «Hoy llevas» del Mostrador lo descuenta.
    public static function devueltoDelMostrador(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): float
    {
        return round((float) DB::table('returns as r')->join('sales as s', 's.id', '=', 'r.sale_id')
            ->where('r.business_id', $negocio)->where('s.channel', 'pos')
            ->whereIn('r.status', CuentaDeLaDevolucion::HECHAS)
            ->whereBetween('r.created_at', [$desde, $hasta])
            ->sum('r.store_amount'), 2);
    }

    /** @return array{0: Collection<int, Venta>, 1: Collection<int, Devuelta>, 2: Collection<int, Abono>} */
    private static function filas(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): array
    {
        $diaApp = '(('.VentasDelNegocio::DIA_DE_LA_PLATA_SQL.') AT TIME ZONE \''.self::ZONA.'\')::date';
        $dia = fn (string $columna) => "(({$columna}) AT TIME ZONE '".self::ZONA."')::date";
        $vigente = DB::raw(Payment::vigenteSql('sales.id'));
        $forma = 'CASE WHEN pv.payment_method_id IS NULL OR pv.payment_method_id = 1 THEN \'efectivo\''
            .' WHEN pv.payment_method_id = '.CreditoDeTienda::METODO." THEN 'fiado'"
            .' WHEN pv.payment_method_id = '.SaldoAFavor::METODO." THEN 'saldo_a_favor' ELSE 'digital' END";
        $puso = VentasDelNegocio::BONO_SQL.' + '.VentasDelNegocio::OTROS_DE_VECIPAYA_SQL;
        $importe = VentasDelNegocio::IMPORTE_APP;
        $devueltas = fn (string $valor) => 'COUNT(*) FILTER (WHERE '.$valor.' > 0 AND (SELECT COALESCE(SUM(rd.store_amount), 0)'
            ." FROM returns rd WHERE rd.sale_id = sales.id AND rd.status IN ('".implode("', '", CuentaDeLaDevolucion::HECHAS)."'))"
            .' >= '.$valor.' - 0.01) as devueltas';

        // El pedido vale lo de la tienda (sin domicilio); lo que pagó el cliente sale sin bono ni saldo.
        $app = VentasDelNegocio::pedidosDeLaApp($negocio, $desde, $hasta)->withoutEagerLoads()->toBase()
            ->leftJoin('payments as pv', 'pv.id', '=', $vigente)
            ->selectRaw("{$diaApp} as dia, 'app' as origen, {$forma} as forma")
            ->selectRaw("CASE WHEN sales.fulfillment_type = 'pickup' THEN 'recogido' ELSE 'domicilio' END as entrega")
            ->selectRaw('COUNT(*) as n, COALESCE(SUM('.$importe.'), 0) as vendido')
            ->selectRaw($devueltas("({$importe})"))
            ->selectRaw("COALESCE(SUM({$puso}), 0) as puso")
            ->selectRaw('COALESCE(SUM(LEAST('.SaldoAFavor::pagadoSql('sales.id')." , {$importe} - ({$puso}))), 0) as saldo")
            ->groupBy(DB::raw($diaApp), DB::raw($forma), DB::raw("CASE WHEN sales.fulfillment_type = 'pickup' THEN 'recogido' ELSE 'domicilio' END"));

        $pos = VentasDelNegocio::delMostrador($negocio, $desde, $hasta)
            ->leftJoin('payments as pv', 'pv.id', '=', $vigente)
            ->selectRaw($dia('sales.created_at')." as dia, 'pos' as origen, {$forma} as forma, 'mostrador' as entrega")
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(sales.total), 0) as vendido, 0 as puso, 0 as saldo')
            ->selectRaw($devueltas('sales.total'))
            ->groupBy(DB::raw($dia('sales.created_at')), DB::raw($forma));

        $ventas = $app->get()->concat($pos->get())->map(fn ($f) => (object) [
            'dia' => (string) $f->dia, 'origen' => (string) $f->origen, 'forma' => (string) $f->forma,
            'entrega' => (string) $f->entrega, 'n' => (int) $f->n, 'devueltas' => (int) $f->devueltas, 'vendido' => (float) $f->vendido,
            'puso' => (float) $f->puso, 'saldo' => (float) $f->saldo,
        ]);

        return [$ventas, self::devueltas($negocio, $desde, $hasta), self::abonos($negocio, $desde, $hasta)];
    }

    // Por el día en que se devolvió, como el Cierre; cada salida de plata dice por dónde fue.
    /** @return Collection<int, Devuelta> */
    private static function devueltas(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): Collection
    {
        $dia = "((r.created_at) AT TIME ZONE '".self::ZONA."')::date";
        $base = fn () => DB::table('returns as r')->join('sales as s', 's.id', '=', 'r.sale_id')
            ->where('r.business_id', $negocio)->whereIn('r.status', CuentaDeLaDevolucion::HECHAS)
            ->whereBetween('r.created_at', [$desde, $hasta]);

        $resta = $base()->selectRaw("{$dia} as dia, s.channel as canal, 'resta' as ruta, COALESCE(SUM(r.store_amount), 0) as monto")
            ->groupBy(DB::raw($dia), 's.channel')->get();

        $ruta = 'CASE WHEN pr.provider_refund_id LIKE \''.RegistroDeLaDevolucion::POR_CAJA.'%\' THEN \'caja\''
            .' WHEN pr.provider_refund_id LIKE \''.RegistroDeLaDevolucion::POR_FIADO.'%\' THEN \'fiado\''
            .' WHEN pr.provider_refund_id LIKE \''.RegistroDeLaDevolucion::POR_SALDO.'%\' THEN \'saldo\''
            ." WHEN pr.provider_refund_id IS NULL OR pr.provider_refund_id LIKE 'manual:%' THEN 'por_hacer'"
            ." ELSE 'fuera_de_caja' END";
        $salidas = $base()->join('payment_refunds as pr', 'pr.return_id', '=', 'r.id')->where('pr.status', '<>', 'failed')
            ->selectRaw("{$dia} as dia, s.channel as canal, {$ruta} as ruta, COALESCE(SUM(pr.amount), 0) as monto")
            ->groupBy(DB::raw($dia), 's.channel', DB::raw($ruta))->get();

        return $resta->concat($salidas)->map(fn ($f) => (object) [
            'dia' => (string) $f->dia, 'canal' => $f->canal === 'pos' ? 'mostrador' : 'app',
            'ruta' => (string) $f->ruta, 'monto' => (float) $f->monto,
        ]);
    }

    /** @return Collection<int, Abono> */
    private static function abonos(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): Collection
    {
        $dia = "((m.created_at) AT TIME ZONE '".self::ZONA."')::date";

        $metodo = CreditoDeTienda::MEDIO_DEL_ABONO_SQL;
        $medio = "CASE WHEN {$metodo} IS NULL THEN 'sin_dato' WHEN {$metodo} = ".CreditoDeTienda::EFECTIVO." THEN 'efectivo'"
            ." WHEN {$metodo} = ".PagoEnLinea::QR." THEN 'qr' WHEN {$metodo} = ".PagoEnLinea::DATAFONO." THEN 'datafono'"
            ." WHEN {$metodo} = ".VentasDelNegocio::TRANSFERENCIA." THEN 'transferencia' ELSE 'otro' END";

        return VentasDelNegocio::abonos($negocio, $desde, $hasta)
            ->select(DB::raw("{$dia} as dia"), DB::raw("{$medio} as medio"), DB::raw('COALESCE(SUM(-m.amount), 0) as monto'))
            ->groupBy(DB::raw($dia), DB::raw($medio))->get()
            ->map(fn ($f) => (object) ['dia' => (string) $f->dia, 'medio' => (string) $f->medio, 'monto' => (float) $f->monto]);
    }

    /**
     * @param  Collection<int, Venta>  $ventas
     * @param  Collection<int, Devuelta>  $devueltas
     * @param  Collection<int, Abono>  $abonos
     * @return array<string, mixed>
     */
    private static function sumar(Collection $ventas, Collection $devueltas, Collection $abonos): array
    {
        $r = fn (float $v) => round($v, 2);
        $app = $ventas->where('origen', 'app');
        $pos = $ventas->where('origen', 'pos');
        // Lo que pagó el cliente por ese medio: sin lo que puso VeciPa'Ya ni lo pagado con saldo.
        $pagado = fn (Collection $f) => (float) $f->sum(fn ($x) => $x->vendido - $x->puso - $x->saldo);

        $porForma = [];
        foreach (self::FORMAS as $f) {
            $deApp = $r($pagado($app->where('forma', $f)));
            $dePos = $r($pagado($pos->where('forma', $f)));
            $porForma[$f] = ['app' => $deApp, 'mostrador' => $dePos, 'total' => $r($deApp + $dePos)];
        }
        // Pagado del todo con saldo a favor: la tienda ya tenía esa plata desde la devolución.
        $soloSaldo = $r($pagado($ventas->where('forma', 'saldo_a_favor')));
        $porForma['saldo_a_favor'] = ['total' => $r((float) $ventas->sum('saldo') + $soloSaldo)];
        $porForma['puso_vecipaya'] = ['total' => $r((float) $ventas->sum('puso'))];

        $vendidoApp = $r((float) $app->sum('vendido'));
        $vendidoPos = $r((float) $pos->sum('vendido'));
        $resta = $devueltas->where('ruta', 'resta');
        $devApp = $r((float) $resta->where('canal', 'app')->sum('monto'));
        $devPos = $r((float) $resta->where('canal', 'mostrador')->sum('monto'));
        $salio = fn (string $ruta, ?string $canal = null) => $r((float) $devueltas->where('ruta', $ruta)
            ->when($canal, fn ($c) => $c->where('canal', $canal))->sum('monto'));
        $devuelto = [
            'caja' => $salio('caja'), 'fiado' => $salio('fiado'), 'saldo' => $salio('saldo'),
            'fuera_de_caja' => $salio('fuera_de_caja'), 'fuera_de_caja_app' => $salio('fuera_de_caja', 'app'),
            'fuera_de_caja_mostrador' => $salio('fuera_de_caja', 'mostrador'), 'por_hacer' => $salio('por_hacer'),
        ];
        $salioDelMostrador = $salio('caja', 'mostrador') + $devuelto['fuera_de_caja_mostrador'];
        $abonado = $r((float) $abonos->sum('monto'));
        $abonosPorMedio = collect(self::MEDIOS_DEL_ABONO)
            ->map(fn (string $label, string $medio) => ['medio' => $medio, 'label' => $label,
                'total' => $r((float) $abonos->where('medio', $medio)->sum('monto'))])
            ->filter(fn (array $m) => $m['total'] >= 0.01)->values()->all();
        $vendido = $r($vendidoApp + $vendidoPos - $devApp - $devPos);
        $recogidos = $app->where('entrega', 'recogido');
        $aDomicilio = $app->where('entrega', 'domicilio');

        return [
            // Lo vendido: pedidos entregados (sin domicilio) + Mostrador cobrado − lo devuelto.
            'vendido' => $vendido,
            'vendido_antes_de_devoluciones' => $r($vendidoApp + $vendidoPos),
            'vendido_app' => $vendidoApp,
            'vendido_mostrador' => $vendidoPos,
            'devoluciones' => $r($devApp + $devPos),
            'devoluciones_app' => $devApp,
            'devoluciones_mostrador' => $devPos,
            'pedidos' => (int) $app->sum('n'),
            'pedidos_recogidos' => (int) $recogidos->sum('n'),
            'pedidos_a_domicilio' => (int) $aDomicilio->sum('n'),
            'vendido_recogidos' => $r((float) $recogidos->sum('vendido')),
            'vendido_a_domicilio' => $r((float) $aDomicilio->sum('vendido')),
            'ventas_mostrador' => (int) $pos->sum('n'),
            // De las contadas arriba, las que se devolvieron del todo: ya no quedó venta.
            'pedidos_devueltos' => (int) $app->sum('devueltas'),
            'ventas_mostrador_devueltas' => (int) $pos->sum('devueltas'),
            // Suma vendido_antes_de_devoluciones: efectivo + digital + fiado + saldo a favor + bono.
            'por_forma' => $porForma,
            'devuelto' => $devuelto,
            // El efectivo de las ventas menos el que salió de la caja al devolver.
            'efectivo_neto' => $r($porForma['efectivo']['total'] - $devuelto['caja']),
            'fiado_neto' => $r($porForma['fiado']['total'] - $devuelto['fiado']),
            'abonos' => $abonado,
            // De los abonos, los que pagaron en billetes: están en la caja aunque no sean venta de hoy.
            'abonos_efectivo' => $r((float) $abonos->where('medio', 'efectivo')->sum('monto')),
            // Los de antes sin medio: «no se sabe», nunca se cuentan como efectivo de la caja.
            'abonos_sin_dato' => $r((float) $abonos->where('medio', 'sin_dato')->sum('monto')),
            // Los abonos por su medio, en orden fijo y sin ceros: suman `abonos`.
            'abonos_por_medio' => $abonosPorMedio,
            // Lo que entró: lo vendido sin lo fiado, menos la plata que salió al devolver, más los abonos.
            'entro' => $r($vendidoApp + $vendidoPos - $porForma['fiado']['total']
                - $devuelto['caja'] - $devuelto['fuera_de_caja'] + $abonado),
            // De `entro`, lo del Mostrador: sus ventas cobradas, menos lo que devolvió, más los abonos.
            'entro_mostrador' => $r($porForma['efectivo']['mostrador'] + $porForma['digital']['mostrador']
                - $salioDelMostrador + $abonado),
        ];
    }
}
