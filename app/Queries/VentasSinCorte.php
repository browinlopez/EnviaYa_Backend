<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Order\OrdersSales;
use App\Services\PagoEnLinea;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Lo que entra al corte de cada tienda, día por día (de Bogotá), y si ya está en un corte.
final class VentasSinCorte
{
    private const DIA_SQL = "(s.created_at AT TIME ZONE 'America/Bogota')::date";

    // Hasta un año atrás: lo que quedó sin corte se ve aunque sea viejo.
    private const DIAS_ATRAS = 365;

    // Los días recientes que se resumen arriba: vendieron, con corte y sin corte.
    private const DIAS_DEL_RESUMEN = 14;

    /** @return array{hasta: string, negocios: list<array<string, mixed>>, dias: list<array<string, mixed>>} */
    public static function resumen(?string $hasta = null): array
    {
        $hasta = CarbonImmutable::parse($hasta ?? CarbonImmutable::now('America/Bogota')->toDateString())->toDateString();
        $filas = self::filas(CarbonImmutable::parse($hasta)->subDays(self::DIAS_ATRAS)->toDateString(), $hasta);

        return [
            'hasta' => $hasta,
            'negocios' => self::pendientesPorNegocio($filas),
            'dias' => self::resumenPorDia($filas, CarbonImmutable::parse($hasta)->subDays(self::DIAS_DEL_RESUMEN - 1)->toDateString()),
        ];
    }

    // Una fila por tienda y día: cuántos pedidos entran al corte y cuántos de esos ya están en uno.
    /** @return Collection<int, \stdClass> */
    private static function filas(string $desde, string $hasta): Collection
    {
        $bold = implode(', ', PagoEnLinea::DE_BOLD);
        $canales = "'".implode("', '", OrdersSales::CANALES_DE_PEDIDO)."'";
        $enCorte = "EXISTS (SELECT 1 FROM settlement_items si WHERE si.sale_id = s.id AND si.settlement_type = 'business')";
        // Como el corte: pedidos de la app y del chat, y el mostrador cobrado por Bold.
        $entra = "(s.channel IN ({$canales}) OR (s.channel = 'pos' AND cobro.payment_method_id IN ({$bold})))";
        $vendido = "CASE WHEN s.channel = 'pos' THEN s.total ELSE s.subtotal END";

        return DB::table('sales as s')
            ->join('businesses as b', 'b.id', '=', 's.business_id')
            // Como el corte, solo lo que tiene un pago aprobado.
            ->joinLateral(DB::table('payments as p')->whereColumn('p.sale_id', 's.id')->where('p.status', 'succeeded')
                ->orderByDesc('p.id')->limit(1)->select('p.payment_method_id'), 'cobro')
            ->where('s.status', 'completed')
            ->whereRaw($entra)
            ->whereRaw(self::DIA_SQL.' between ? and ?', [$desde, $hasta])
            ->groupBy('s.business_id', 'b.name', DB::raw(self::DIA_SQL))
            ->orderBy(DB::raw(self::DIA_SQL))
            ->select('s.business_id', 'b.name')
            ->selectRaw(self::DIA_SQL.'::text as dia')
            ->selectRaw('count(*)::int as pedidos')
            ->selectRaw("count(*) FILTER (WHERE NOT {$enCorte})::int as sin_corte")
            ->selectRaw("coalesce(sum({$vendido}) FILTER (WHERE NOT {$enCorte}), 0)::float as vendido_sin_corte")
            ->get();
    }

    /**
     * @param  Collection<int, \stdClass>  $filas
     * @return list<array<string, mixed>>
     */
    private static function pendientesPorNegocio(Collection $filas): array
    {
        return $filas->where('sin_corte', '>', 0)->groupBy('business_id')->map(function (Collection $dias) {
            $primera = $dias->first();

            return [
                'business_id' => (int) $primera->business_id,
                'name' => (string) $primera->name,
                'pedidos' => (int) $dias->sum('sin_corte'),
                'vendido' => round((float) $dias->sum('vendido_sin_corte'), 2),
                'primer_dia' => (string) $primera->dia,
                'ultimo_dia' => (string) $dias->last()->dia,
                'dias' => $dias->map(fn ($d) => [
                    'fecha' => (string) $d->dia, 'pedidos' => (int) $d->sin_corte, 'vendido' => round((float) $d->vendido_sin_corte, 2),
                ])->values()->all(),
            ];
        })->sortBy('primer_dia')->values()->all();
    }

    /**
     * @param  Collection<int, \stdClass>  $filas
     * @return list<array<string, mixed>>
     */
    private static function resumenPorDia(Collection $filas, string $desde): array
    {
        return $filas->where('dia', '>=', $desde)->groupBy('dia')->map(fn (Collection $tiendas, string $dia) => [
            'fecha' => $dia,
            'vendieron' => $tiendas->count(),
            'con_corte' => $tiendas->where('sin_corte', 0)->count(),
            'sin_corte' => $tiendas->where('sin_corte', '>', 0)
                ->map(fn ($t) => ['business_id' => (int) $t->business_id, 'name' => (string) $t->name])->values()->all(),
        ])->sortByDesc('fecha')->values()->all();
    }
}
