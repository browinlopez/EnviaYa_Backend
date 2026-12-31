<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Payment\Payment;
use App\Services\CreditoDeTienda;
use App\Services\Devoluciones\CuentaDeLaDevolucion;
use App\Services\Devoluciones\SaldoAFavor;
use App\Services\PagoEnLinea;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// La plata va por el día de la venta en Bogotá (el programado, su día), igual que el Cierre.
/** @phpstan-type Fila object{dia: string, origen: string, forma: string, n: int, vendido: float, cobrado: float, saldo: float}&\stdClass */
final class PlataDelDia
{
    public const FORMAS = ['efectivo', 'qr', 'en_linea', 'fiado', 'transferencia'];

    // Los bolsillos de los filtros: el saldo a favor aparte, porque era plata que ya tenía la tienda.
    public const BOLSILLOS = ['efectivo' => ['efectivo'], 'fiado' => ['fiado'], 'app' => ['qr', 'en_linea', 'transferencia'], 'saldo' => ['saldo_a_favor']];

    private const DIA_SQL = '(('.VentasDelNegocio::DIA_DE_LA_PLATA_SQL.") AT TIME ZONE 'America/Bogota')::date";

    // Una fila por día, origen y forma: lo vendido (como el Cierre) y lo cobrado, sin el saldo a favor.
    /**
     * @return Collection<int, Fila>
     */
    public static function filas(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): Collection
    {
        // La forma con que de verdad se pagó: el pago vigente, igual que el Cierre del día.
        $formaApp = 'CASE WHEN pv.payment_method_id = 1 THEN \'efectivo\' WHEN pv.payment_method_id = '
            .SaldoAFavor::METODO." THEN 'saldo_a_favor' WHEN pv.payment_method_id IN ("
            .implode(', ', PagoEnLinea::DE_BOLD).") THEN 'qr' WHEN pv.payment_method_id = ".CreditoDeTienda::METODO." THEN 'fiado' ELSE 'en_linea' END";
        // El mostrador sin pago es efectivo, como en el Cierre; la transferencia vieja va aparte.
        $formaPos = "CASE WHEN pv.payment_method_id IS NULL OR pv.payment_method_id = 1 THEN 'efectivo' WHEN pv.payment_method_id = "
            .VentasDelNegocio::TRANSFERENCIA." THEN 'transferencia' WHEN pv.payment_method_id = "
            .CreditoDeTienda::METODO." THEN 'fiado' ELSE 'qr' END";
        $vigente = DB::raw(Payment::vigenteSql('sales.id'));

        $app = VentasDelNegocio::pedidosDeLaApp($negocio, $desde, $hasta)->withoutEagerLoads()->toBase()
            ->leftJoin('payments as pv', 'pv.id', '=', $vigente)
            ->selectRaw(self::DIA_SQL." as dia, 'app' as origen, {$formaApp} as forma, COUNT(*) as n")
            ->selectRaw('COALESCE(SUM('.VentasDelNegocio::IMPORTE_APP.'), 0) as vendido, COALESCE(SUM(sales.total - '.SaldoAFavor::pagadoSql('sales.id').'), 0) as cobrado')
            ->selectRaw('COALESCE(SUM('.SaldoAFavor::pagadoSql('sales.id').'), 0) as saldo')
            ->groupBy(DB::raw(self::DIA_SQL), DB::raw($formaApp));

        $pos = VentasDelNegocio::delMostrador($negocio, $desde, $hasta)
            ->leftJoin('payments as pv', 'pv.id', '=', $vigente)
            ->selectRaw(self::DIA_SQL." as dia, 'pos' as origen, {$formaPos} as forma, COUNT(*) as n")
            ->selectRaw('COALESCE(SUM(sales.total), 0) as vendido, COALESCE(SUM(sales.total), 0) as cobrado, 0 as saldo')
            ->groupBy(DB::raw(self::DIA_SQL), DB::raw($formaPos));

        // Lo devuelto resta el día en que se devolvió, como en Cuánto te queda: no reescribe días pasados.
        $diaDevuelto = "(returns.created_at AT TIME ZONE 'America/Bogota')::date";
        $devueltas = DB::table('returns')->where('business_id', $negocio)->whereIn('status', CuentaDeLaDevolucion::HECHAS)
            ->whereBetween('created_at', [$desde, $hasta])
            ->selectRaw("{$diaDevuelto} as dia, 'devolucion' as origen, 'devolucion' as forma, 0 as n")
            ->selectRaw('-COALESCE(SUM(store_amount), 0) as vendido, 0 as cobrado, 0 as saldo')
            ->groupBy(DB::raw($diaDevuelto));

        return $app->get()->concat($pos->get())->concat($devueltas->get())->map(fn ($f) => (object) [
            'dia' => (string) $f->dia, 'origen' => (string) $f->origen, 'forma' => (string) $f->forma,
            'n' => (int) $f->n, 'vendido' => round((float) $f->vendido, 2), 'cobrado' => round((float) $f->cobrado, 2),
            'saldo' => round((float) $f->saldo, 2),
        ]);
    }

    // Las cifras de un grupo de filas: lo que el panel antes sumaba fila por fila.
    /**
     * @param  Collection<int, Fila>  $filas
     * @return array{vendido: float, vendido_antes_de_devoluciones: float, devoluciones: float, cobrado: float, pedidos: int, ventas_mostrador: int, por_forma: array<string, float>, pagado_con_saldo: float}
     */
    public static function cifras(Collection $filas): array
    {
        $porForma = [];
        foreach (self::FORMAS as $f) {
            $porForma[$f] = round((float) $filas->where('forma', $f)->sum('cobrado'), 2);
        }

        $devuelto = round(-(float) $filas->where('origen', 'devolucion')->sum('vendido'), 2);

        return [
            // Ya sin lo devuelto: la misma cifra de ventas que Cuánto te queda y el Cierre.
            'vendido' => round((float) $filas->sum('vendido'), 2),
            'vendido_antes_de_devoluciones' => round((float) $filas->sum('vendido') + $devuelto, 2),
            'devoluciones' => $devuelto,
            'cobrado' => round((float) $filas->sum('cobrado'), 2),
            'pedidos' => (int) $filas->where('origen', 'app')->sum('n'),
            'ventas_mostrador' => (int) $filas->where('origen', 'pos')->sum('n'),
            'por_forma' => $porForma,
            // Lo que los clientes pagaron con su saldo a favor: no entra a cobrado porque ya era de la tienda.
            'pagado_con_saldo' => round((float) $filas->sum('saldo'), 2),
        ];
    }

    /** @return array{desde: string, hasta: string, totales: array<string, mixed>, dias: list<array<string, mixed>>} */
    public static function porDia(int $negocio, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $filas = self::filas($negocio, $desde->startOfDay(), $hasta->endOfDay());
        $dias = [];

        for ($dia = $desde->startOfDay(); $dia->lte($hasta); $dia = $dia->addDay()) {
            $fecha = $dia->toDateString();
            $dias[] = ['fecha' => $fecha, ...self::cifras($filas->where('dia', $fecha))];
        }

        return ['desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString(), 'totales' => self::cifras($filas), 'dias' => $dias];
    }
}
