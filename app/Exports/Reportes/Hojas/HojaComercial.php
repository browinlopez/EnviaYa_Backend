<?php

declare(strict_types=1);

namespace App\Exports\Reportes\Hojas;

class HojaComercial extends HojaDelPanel
{
    public function title(): string
    {
        return 'Comercial';
    }

    protected function encabezado(): string
    {
        return 'Reporte comercial';
    }

    protected function columnas(): array
    {
        return ['A' => 40, 'B' => 18, 'C' => 18, 'D' => 16];
    }

    protected function cuerpo(): void
    {
        $r = $this->datosDe('commercial');
        $t = $r['totals'] ?? [];
        $p = $r['previous'] ?? [];
        $this->lectura($r);

        $this->seccion('Las cifras clave');
        $this->cifras([
            ['Unidades vendidas', $this->cifra($t['units'] ?? 0, $p['units'] ?? 0), self::ENTERO],
            ['Pedidos', $this->cifra($t['orders'] ?? 0, $p['orders'] ?? 0), self::ENTERO],
            ['Unidades por pedido', $this->cifra($t['units_per_order'] ?? 0, $p['units_per_order'] ?? 0), self::DECIMAL],
            ['Referencias vendidas', $this->cifra($t['distinct_products'] ?? 0, $p['distinct_products'] ?? 0), self::ENTERO],
        ]);
        $this->fila();

        $this->seccion('Productos más vendidos');
        $this->tabla(
            ['Producto', 'Unidades', 'Ventas'],
            array_map(fn ($x) => [$x['name'], (float) $x['sold'], (float) $x['revenue']], $r['top_products'] ?? []),
            [1 => self::ENTERO, 2 => self::PESOS],
        );
        $this->fila();

        $total = array_sum(array_map(fn ($c) => (float) $c['revenue'], $r['by_category'] ?? []));
        $this->seccion('Por categoría');
        $this->tabla(
            ['Categoría', 'Unidades', 'Ventas', '% de las ventas'],
            array_map(fn ($c) => [
                $c['name'], (float) $c['units'], (float) $c['revenue'],
                $total > 0 ? (float) $c['revenue'] / $total : null,
            ], $r['by_category'] ?? []),
            [1 => self::ENTERO, 2 => self::PESOS, 3 => self::PORCENTAJE],
        );
    }
}
