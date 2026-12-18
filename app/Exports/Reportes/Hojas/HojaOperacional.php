<?php

declare(strict_types=1);

namespace App\Exports\Reportes\Hojas;

class HojaOperacional extends HojaDelPanel
{
    public function title(): string
    {
        return 'Operacional';
    }

    protected function encabezado(): string
    {
        return 'Reporte operacional';
    }

    protected function columnas(): array
    {
        return ['A' => 34, 'B' => 16, 'C' => 16, 'D' => 14, 'E' => 12, 'F' => 16];
    }

    protected function cuerpo(): void
    {
        $r = $this->datosDe('operational');
        $t = $r['totals'] ?? [];
        $p = $r['previous'] ?? [];
        $this->lectura($r);

        $this->seccion('Las cifras clave');
        $this->cifras([
            ['Pedidos hechos', $this->cifra($t['total_orders'] ?? 0, $p['total_orders'] ?? 0), self::ENTERO],
            ['Entregados', $this->cifra($t['delivered'] ?? 0, $p['delivered'] ?? 0), self::ENTERO],
            ['Entregas a tiempo', $this->cifra($t['on_time_rate'] ?? null, $p['on_time_rate'] ?? null), self::PORCENTAJE],
            ['Cumplimiento', $this->cifra($t['fulfillment_rate'] ?? null, $p['fulfillment_rate'] ?? null), self::PORCENTAJE],
            ['Minutos promedio de entrega', $this->cifra($t['avg_minutes'] ?? null, $p['avg_minutes'] ?? null), self::DECIMAL],
            ['Pedidos por domiciliario', $this->cifra($t['orders_per_courier'] ?? null, $p['orders_per_courier'] ?? null), self::DECIMAL],
        ]);
        $this->fila();

        $this->seccion('Domiciliarios');
        $this->tabla(
            ['Domiciliario', 'Entregas', 'Min. promedio', 'A tiempo', 'Tarde', 'Ganó'],
            array_map(fn ($c) => [
                $c['name'], $c['delivered'], $c['avg_minutes'], $this->pct($c['on_time_rate']), $c['late'], (float) $c['earnings'],
            ], $r['couriers'] ?? []),
            [1 => self::ENTERO, 2 => self::DECIMAL, 3 => self::PORCENTAJE, 4 => self::ENTERO, 5 => self::PESOS],
        );
        $this->fila();

        $this->seccion('Día a día');
        $this->tabla(
            ['Día', 'Entregados', 'Cancelados'],
            array_map(fn ($d) => [$d['date'], $d['delivered'], $d['cancelled']], $r['series'] ?? []),
            [1 => self::ENTERO, 2 => self::ENTERO],
        );
    }
}
