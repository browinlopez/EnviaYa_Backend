<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order\AsignacionDeEntrega;
use App\Models\Order\OrdersSales;
use App\Queries\PedidosComoAntes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Índice 0–100 de cada domiciliario con UNA tienda: solo cuentan los pedidos de esa tienda.
final class DesempenoDeDomiciliarios
{
    public const DIAS = 30;

    public const PESOS = ['calidad' => 40, 'entrega' => 30, 'puntualidad' => 15, 'cumplimiento' => 15];

    public const PENALIZACION_REASIGNADAS = 5;

    // Con menos entregas que esto en la tienda, el índice se muestra pero no se le da nivel.
    public const MUESTRA_MINIMA = 10;

    public const ORO = 85;

    public const PLATA = 70;

    // Solo estos fallos son del domiciliario; el comprador, la dirección o un accidente no le restan.
    public const FALLOS_ATRIBUIBLES = ['producto_danado', 'otro'];

    // Así marca `NovedadesDeEntrega::soltar` lo que suelta; la central también devuelve, sin prefijo.
    public const SEMANAS = 8;

    public const PREFIJO_SOLTADO = 'Soltado:';

    /** @return array{periodo: array{desde: string, hasta: string}, domiciliarios: list<array<string, mixed>>, niveles: array<string, int>} */
    public function deLaTienda(int $negocioId, ?CarbonImmutable $hoy = null): array
    {
        $hasta = ($hoy ?? CarbonImmutable::now())->endOfDay();
        $desde = $hasta->subDays(self::DIAS - 1)->startOfDay();
        $hastaAntes = $desde->subSecond();
        $desdeAntes = $desde->subDays(self::DIAS);

        $ahora = $this->cifras($negocioId, $desde, $hasta);
        $antes = $this->cifras($negocioId, $desdeAntes, $hastaAntes);

        $ids = DB::table('business_couriers')->where('business_id', $negocioId)->where('status', 1)
            ->pluck('courier_id')->map(fn ($id) => (int) $id)
            ->merge(array_keys($ahora))->unique()->values();

        $semanas = $this->semanas($negocioId, $hasta);

        $nombres = DB::table('couriers as c')->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->whereIn('c.id', $ids)->pluck('u.name', 'c.id');

        $filas = $ids->map(function (int $id) use ($ahora, $antes, $nombres, $semanas) {
            $c = $ahora[$id] ?? self::vacio();
            $metricas = self::metricas($c);
            $score = self::puntaje($metricas);
            $previo = isset($antes[$id]) ? self::puntaje(self::metricas($antes[$id])) : null;
            $provisional = $c['entregados'] < self::MUESTRA_MINIMA;

            return [
                'domiciliary_id' => $id,
                'name' => $nombres[$id] ?? null,
                'score' => $score,
                'tier' => self::nivel($score, $provisional),
                'provisional' => $provisional,
                'tendencia' => $score !== null && $previo !== null ? round($score - $previo, 1) : null,
                'metricas' => $metricas,
                'muestra' => [
                    'asignaciones' => $c['asignaciones'],
                    'entregados' => $c['entregados'],
                    'resenas' => $c['resenas'],
                ],
                'semanas' => $semanas['fechas']->map(fn (string $desde, int $i) => [
                    'desde' => $desde,
                    'entregas' => $semanas['conteos'][$id][$i] ?? 0,
                ])->all(),
                'contexto' => [
                    'ventas' => $c['ventas'],
                    'domicilios' => $c['domicilios'],
                    'le_pagas' => $c['le_pagas'],
                ],
            ];
        })->sort(fn ($a, $b) => self::rango($b) <=> self::rango($a))->values();

        $niveles = ['oro' => 0, 'plata' => 0, 'bronce' => 0, 'provisional' => 0];
        foreach ($filas as $f) {
            $niveles[$f['tier']]++;
        }

        return [
            'periodo' => ['desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString()],
            'domiciliarios' => $filas->all(),
            'niveles' => $niveles,
        ];
    }

    /**
     * @param  array<string, int|float|null>  $c
     * @return array<string, array{valor: ?float, base: int}>
     */
    public static function metricas(array $c): array
    {
        $juzgables = $c['entregados'] + $c['fallidos'];

        $r = fn (?float $v) => $v === null ? null : round($v, 4);

        return array_map(fn ($m) => ['valor' => $r($m['valor']), 'base' => $m['base']], [
            'calidad' => [
                'valor' => $c['resenas'] ? self::acotar(((float) $c['estrellas'] - 1) / 4) : null,
                'base' => (int) $c['resenas'],
            ],
            'entrega' => ['valor' => $juzgables ? $c['entregados'] / $juzgables : null, 'base' => (int) $juzgables],
            'puntualidad' => ['valor' => $c['medidos'] ? $c['a_tiempo'] / $c['medidos'] : null, 'base' => (int) $c['medidos']],
            'cumplimiento' => [
                'valor' => $c['asignaciones'] ? 1 - $c['soltados'] / $c['asignaciones'] : null,
                'base' => (int) $c['asignaciones'],
            ],
            'reasignaciones' => [
                'valor' => $c['asignaciones'] ? $c['reasignadas'] / $c['asignaciones'] : null,
                'base' => (int) $c['reasignadas'],
            ],
        ]);
    }

    /** @param  array<string, array{valor: ?float, base: int}>  $m */
    public static function puntaje(array $m): ?float
    {
        // Sin un pedido entregado o fallado no hay qué juzgar: no soltar nada no basta para un 100.
        if ($m['entrega']['valor'] === null) {
            return null;
        }

        $suma = 0.0;
        $pesos = 0;
        foreach (self::PESOS as $clave => $peso) {
            if ($m[$clave]['valor'] !== null) {
                $suma += $peso * $m[$clave]['valor'];
                $pesos += $peso;
            }
        }

        if ($pesos === 0) {
            return null;
        }

        // Lo que no se pudo medir no suma ni resta: su peso se reparte entre lo que sí.
        $puntaje = $suma / $pesos * 100 - self::PENALIZACION_REASIGNADAS * ($m['reasignaciones']['valor'] ?? 0);

        return round(max(0, min(100, $puntaje)), 1);
    }

    // Los Provisionales van detrás: un 100 con tres entregas no le gana a un 90 con cuarenta.
    /** @param  array<string, mixed>  $fila
     * @return array{int, float, int} */
    private static function rango(array $fila): array
    {
        $con = $fila['score'] === null ? 0 : ($fila['provisional'] ? 1 : 2);

        return [$con, (float) ($fila['score'] ?? 0), (int) $fila['muestra']['entregados']];
    }

    public static function nivel(?float $score, bool $provisional): string
    {
        return match (true) {
            $score === null || $provisional => 'provisional',
            $score >= self::ORO => 'oro',
            $score >= self::PLATA => 'plata',
            default => 'bronce',
        };
    }

    /** @return array<int, array<string, int|float>> */
    private function cifras(int $negocioId, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $c = [];
        $sumar = function (Collection $filas, array $campos) use (&$c) {
            foreach ($filas as $f) {
                $id = (int) $f->courier_id;
                $c[$id] ??= self::vacio();
                foreach ($campos as $campo) {
                    $c[$id][$campo] += (float) $f->{$campo};
                }
            }
        };

        $sumar(DB::table('delivery_assignments as a')
            ->where('a.business_id', $negocioId)->whereBetween('a.assigned_at', [$desde, $hasta])
            ->groupBy('a.courier_id')
            ->get([
                'a.courier_id',
                DB::raw('COUNT(*) as asignaciones'),
                DB::raw("SUM(CASE WHEN a.end_reason = 'reassigned' THEN 1 ELSE 0 END) as reasignadas"),
                DB::raw('SUM(CASE WHEN EXISTS (SELECT 1 FROM delivery_events e WHERE e.delivery_assignment_id = a.id'
                    ." AND e.event_type = '".AsignacionDeEntrega::DEVUELTO."' AND e.notes LIKE '".self::PREFIJO_SOLTADO."%')"
                    .' THEN 1 ELSE 0 END) as soltados'),
            ]), ['asignaciones', 'reasignadas', 'soltados']);

        $minutos = '(EXTRACT(EPOCH FROM (o.delivery_date - o.dispatched_at)) / 60)';
        $sumar(PedidosComoAntes::tabla('o')
            ->where('o.busines_id', $negocioId)->whereBetween('o.sale_date', [$desde, $hasta])
            ->where('o.state', OrdersSales::ENTREGADO)->whereNotNull('o.domiciliary_id')
            ->groupBy('o.domiciliary_id')
            ->get([
                'o.domiciliary_id as courier_id',
                DB::raw('COUNT(*) as entregados'),
                DB::raw('SUM(CASE WHEN o.dispatched_at IS NOT NULL AND o.delivery_date IS NOT NULL'
                    .' AND o.promised_minutes IS NOT NULL THEN 1 ELSE 0 END) as medidos'),
                DB::raw('SUM(CASE WHEN o.dispatched_at IS NOT NULL AND o.delivery_date IS NOT NULL'
                    ." AND o.promised_minutes IS NOT NULL AND {$minutos} <= o.promised_minutes THEN 1 ELSE 0 END) as a_tiempo"),
                DB::raw('COALESCE(SUM(o.total), 0) as ventas'),
                DB::raw('COALESCE(SUM(o.domicilio), 0) as domicilios'),
                DB::raw('COALESCE(SUM(o.domiciliary_fee), 0) as le_pagas'),
            ]), ['entregados', 'medidos', 'a_tiempo', 'ventas', 'domicilios', 'le_pagas']);

        $sumar(DB::table('delivery_issues as i')->join('sales as s', 's.id', '=', 'i.sale_id')
            ->where('s.business_id', $negocioId)->whereBetween('i.created_at', [$desde, $hasta])
            ->whereIn('i.reason', self::FALLOS_ATRIBUIBLES)
            ->groupBy('i.courier_id')
            ->get(['i.courier_id', DB::raw('COUNT(*) as fallidos')]), ['fallidos']);

        $resenas = DB::table('courier_reviews as r')->join('sales as s', 's.id', '=', 'r.sale_id')
            ->where('s.business_id', $negocioId)->whereBetween('r.created_at', [$desde, $hasta])
            ->whereNull('r.hidden_at')->where('r.status', 1)
            ->groupBy('r.courier_id')
            ->get(['r.courier_id', DB::raw('COUNT(*) as resenas'), DB::raw('AVG(r.qualification) as estrellas')]);
        $sumar($resenas, ['resenas', 'estrellas']);

        return $c;
    }

    /** @return array{fechas: Collection<int, string>, conteos: array<int, array<int, int>>} */
    private function semanas(int $negocioId, CarbonImmutable $hasta): array
    {
        $inicio = $hasta->startOfDay()->subDays(self::SEMANAS * 7 - 1);
        $conteos = [];

        $entregas = PedidosComoAntes::tabla('o')
            ->where('o.busines_id', $negocioId)->where('o.sale_date', '>=', $inicio)->where('o.sale_date', '<=', $hasta)
            ->where('o.state', OrdersSales::ENTREGADO)->whereNotNull('o.domiciliary_id')
            ->get(['o.domiciliary_id', 'o.sale_date']);

        foreach ($entregas as $e) {
            $semana = min(self::SEMANAS - 1, intdiv((int) $inicio->diffInDays(CarbonImmutable::parse($e->sale_date)), 7));
            $conteos[(int) $e->domiciliary_id][$semana] = ($conteos[(int) $e->domiciliary_id][$semana] ?? 0) + 1;
        }

        $fechas = collect(range(0, self::SEMANAS - 1))->map(fn (int $i) => $inicio->addDays($i * 7)->toDateString());

        return ['fechas' => $fechas, 'conteos' => $conteos];
    }

    /** @return array<string, int|float> */
    private static function vacio(): array
    {
        return array_fill_keys(['asignaciones', 'reasignadas', 'soltados', 'entregados', 'medidos', 'a_tiempo',
            'fallidos', 'resenas', 'estrellas', 'ventas', 'domicilios', 'le_pagas'], 0);
    }

    private static function acotar(float $v): float
    {
        return max(0.0, min(1.0, $v));
    }
}
