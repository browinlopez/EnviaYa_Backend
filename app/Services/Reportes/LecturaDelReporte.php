<?php

declare(strict_types=1);

namespace App\Services\Reportes;

// Conclusiones del reporte con su tono (bien, mal, ojo, info); las usan la pantalla y el PDF.
class LecturaDelReporte
{
    /** @return list<array{tono:string, texto:string}> */
    public static function de(string $tipo, array $datos): array
    {
        // Las filas llegan como objetos de consulta: se leen como arreglos.
        $datos = json_decode((string) json_encode($datos), true);

        $frases = match ($tipo) {
            'financial' => self::financiero($datos),
            'commercial' => self::comercial($datos),
            'operational' => self::operacional($datos),
            'businesses' => self::negocios($datos),
            'complexes' => self::conjuntos($datos),
            default => [],
        };

        return array_values(array_filter($frases));
    }

    /** Cambio porcentual; null si antes no había base con qué comparar. */
    public static function variacion(mixed $actual, mixed $anterior): ?float
    {
        $a = (float) ($actual ?? 0);
        $b = (float) ($anterior ?? 0);

        return $b > 0 ? round(($a - $b) / $b * 100, 1) : null;
    }

    private static function pesos(mixed $v): string
    {
        return '$ '.number_format((float) $v, 0, ',', '.');
    }

    private static function pct(mixed $v): string
    {
        return number_format((float) $v, 1, ',', '.').' %';
    }

    /** Una frase de «subió/bajó» con su tono; sin base anterior no dice nada. */
    private static function cambio(string $que, mixed $actual, mixed $anterior, bool $subirEsBueno = true): ?array
    {
        $v = self::variacion($actual, $anterior);
        if ($v === null || abs($v) < 1) {
            return null;
        }
        $sube = $v > 0;

        return [
            'tono' => $sube === $subirEsBueno ? 'bien' : 'mal',
            'texto' => $que.' '.($sube ? 'subió' : 'bajó').' '.self::pct(abs($v)).' frente al periodo anterior.',
        ];
    }

    private static function financiero(array $d): array
    {
        $t = $d['totals'] ?? [];
        $p = $d['previous'] ?? [];
        $pos = $d['pos'] ?? [];
        $ventas = (float) ($t['revenue'] ?? 0);
        $mostrador = (float) ($pos['revenue'] ?? 0);

        if ((int) ($t['orders'] ?? 0) === 0 && $mostrador <= 0) {
            return [['tono' => 'ojo', 'texto' => 'No hubo pedidos entregados en el periodo: no hay ingresos que analizar.']];
        }

        $descuentos = (float) ($t['discounts'] ?? 0);
        $bruto = (float) ($t['subtotal'] ?? 0) + $descuentos;

        return [
            self::cambio('El ingreso por pedidos de la app', $ventas, $p['revenue'] ?? 0),
            self::cambio('El ticket promedio', $t['avg_ticket'] ?? 0, $p['avg_ticket'] ?? 0),
            self::cambio('El número de pedidos entregados', $t['orders'] ?? 0, $p['orders'] ?? 0),
            $bruto > 0 && $descuentos / $bruto >= 0.1 ? [
                'tono' => 'ojo',
                'texto' => 'Los descuentos se llevan el '.self::pct($descuentos / $bruto * 100)
                    .' de lo vendido: revisa qué cupones o promociones los generan.',
            ] : null,
            $ventas + $mostrador > 0 && $mostrador > 0 ? [
                'tono' => 'info',
                'texto' => 'El mostrador aporta el '.self::pct($mostrador / ($ventas + $mostrador) * 100)
                    .' de las ventas ('.self::pesos($mostrador).').',
            ] : null,
        ];
    }

    private static function comercial(array $d): array
    {
        $t = $d['totals'] ?? [];
        $p = $d['previous'] ?? [];
        $top = $d['top_products'][0] ?? null;
        $categorias = collect($d['by_category'] ?? []);
        $totalCat = (float) $categorias->sum(fn ($c) => (float) $c['revenue']);
        $lider = $categorias->sortByDesc(fn ($c) => (float) $c['revenue'])->first();
        $catalogo = (int) ($t['catalog_size'] ?? 0);
        $vendidos = (int) ($t['distinct_products'] ?? 0);

        if ((int) ($t['units'] ?? 0) === 0) {
            return [['tono' => 'ojo', 'texto' => 'No se vendió ninguna unidad en el periodo.']];
        }

        return [
            self::cambio('Las unidades vendidas', $t['units'] ?? 0, $p['units'] ?? 0),
            self::cambio('Las unidades por pedido', $t['units_per_order'] ?? 0, $p['units_per_order'] ?? 0),
            $lider && $totalCat > 0 ? [
                'tono' => (float) $lider['revenue'] / $totalCat >= 0.6 ? 'ojo' : 'info',
                'texto' => '«'.$lider['name'].'» es la categoría que más vende: '
                    .self::pct((float) $lider['revenue'] / $totalCat * 100).' de las ventas por categoría.',
            ] : null,
            $top ? ['tono' => 'info', 'texto' => 'El producto más vendido es «'.$top['name'].'» ('
                .number_format((float) $top['sold'], 0, ',', '.').' unidades).'] : null,
            $catalogo > 0 ? [
                'tono' => $vendidos / $catalogo < 0.2 ? 'ojo' : 'info',
                'texto' => 'Se vendieron '.$vendidos.' de las '.$catalogo.' referencias del catálogo ('
                    .self::pct($vendidos / $catalogo * 100).'): '
                    .($vendidos / $catalogo < 0.2 ? 'gran parte del catálogo no rota.' : 'el catálogo rota bien.'),
            ] : null,
        ];
    }

    private static function operacional(array $d): array
    {
        $t = $d['totals'] ?? [];
        $p = $d['previous'] ?? [];

        if ((int) ($t['total_orders'] ?? 0) === 0) {
            return [['tono' => 'ojo', 'texto' => 'No hubo pedidos en el periodo.']];
        }

        $aTiempo = $t['on_time_rate'] ?? null;
        $cumplimiento = $t['fulfillment_rate'] ?? null;
        $lento = collect($d['couriers'] ?? [])->filter(fn ($c) => (int) $c['measured'] >= 3)
            ->sortBy('on_time_rate')->first();

        return [
            $aTiempo !== null ? [
                'tono' => $aTiempo >= 85 ? 'bien' : ($aTiempo >= 70 ? 'ojo' : 'mal'),
                'texto' => 'El '.self::pct($aTiempo).' de las entregas medidas llegó a tiempo'
                    .($aTiempo < 85 ? ': hay que revisar plazos o carga de los domiciliarios.' : '.'),
            ] : null,
            self::cambio('El tiempo promedio de entrega', $t['avg_minutes'] ?? 0, $p['avg_minutes'] ?? 0, false),
            $cumplimiento !== null ? [
                'tono' => $cumplimiento >= 90 ? 'bien' : 'mal',
                'texto' => 'Se entregó el '.self::pct($cumplimiento).' de los pedidos hechos'
                    .($cumplimiento < 90 ? ': el resto se canceló o quedó sin cerrar.' : '.'),
            ] : null,
            $lento && (float) $lento['on_time_rate'] < 70 ? [
                'tono' => 'ojo',
                'texto' => $lento['name'].' es quien más llega tarde ('.self::pct($lento['on_time_rate']).' a tiempo).',
            ] : null,
        ];
    }

    private static function negocios(array $d): array
    {
        $t = $d['totals'] ?? [];
        $filas = collect($d['businesses'] ?? []);
        $sinPedidos = $filas->filter(fn ($b) => (int) $b['orders'] === 0)->count();
        $cancela = $filas->filter(fn ($b) => (int) $b['orders'] >= 5)->sortByDesc('cancel_rate')->first();
        $lider = $filas->sortByDesc('revenue')->first();

        return [
            self::cambio('Lo que vendieron los negocios', $t['revenue'] ?? 0, $d['previous']['revenue'] ?? 0),
            $lider && (float) ($t['top_share'] ?? 0) > 0 ? [
                'tono' => (float) $t['top_share'] >= 50 ? 'ojo' : 'info',
                'texto' => '«'.$lider['name'].'» concentra el '.self::pct($t['top_share']).' de las ventas'
                    .((float) $t['top_share'] >= 50 ? ': la plataforma depende mucho de un solo negocio.' : '.'),
            ] : null,
            $sinPedidos > 0 ? [
                'tono' => 'ojo',
                'texto' => $sinPedidos.' '.($sinPedidos === 1 ? 'negocio activo no recibió' : 'negocios activos no recibieron')
                    .' pedidos en el periodo.',
            ] : null,
            $cancela && (float) $cancela['cancel_rate'] >= 15 ? [
                'tono' => 'mal',
                'texto' => '«'.$cancela['name'].'» cancela el '.self::pct($cancela['cancel_rate']).' de sus pedidos.',
            ] : null,
        ];
    }

    private static function conjuntos(array $d): array
    {
        $t = $d['totals'] ?? [];
        $lider = collect($d['complexes'] ?? [])->sortByDesc('delivered')->first();

        if ((int) ($t['delivered'] ?? 0) === 0) {
            return [['tono' => 'ojo', 'texto' => 'Ningún conjunto recibió entregas en el periodo.']];
        }

        return [
            $lider ? ['tono' => 'info', 'texto' => '«'.$lider['name'].'» es el conjunto con más entregas ('
                .number_format((float) $lider['delivered'], 0, ',', '.').').'] : null,
            ['tono' => 'info', 'texto' => 'Los conjuntos generaron '.self::pesos($t['commission'] ?? 0)
                .' de comisión y '.self::pesos($t['delivery_revenue'] ?? 0).' en domicilios.'],
            ($t['between_neighbors'] ?? 0) > 0 ? ['tono' => 'info', 'texto' => number_format((float) $t['between_neighbors'], 0, ',', '.')
                .' pedidos fueron entre vecinos del mismo conjunto, por '.self::pesos($t['between_neighbors_revenue'] ?? 0).' en domicilios.'] : null,
        ];
    }
}
