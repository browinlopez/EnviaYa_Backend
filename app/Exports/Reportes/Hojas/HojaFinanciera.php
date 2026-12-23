<?php

declare(strict_types=1);

namespace App\Exports\Reportes\Hojas;

class HojaFinanciera extends HojaDelPanel
{
    public function title(): string
    {
        return 'Financiero';
    }

    protected function encabezado(): string
    {
        return 'Reporte financiero';
    }

    protected function columnas(): array
    {
        return ['A' => 36, 'B' => 18, 'C' => 18, 'D' => 14, 'E' => 16];
    }

    protected function cuerpo(): void
    {
        $r = $this->datosDe('financial');
        $t = $r['totals'] ?? [];
        $p = $r['previous'] ?? [];
        $this->lectura($r);

        $this->seccion('Las cifras clave');
        $this->cifras([
            ['Ingresos de la app', $this->cifra($t['revenue'] ?? 0, $p['revenue'] ?? 0), self::PESOS],
            ['Pedidos entregados', $this->cifra($t['orders'] ?? 0, $p['orders'] ?? 0), self::ENTERO],
            ['Ticket promedio', $this->cifra($t['avg_ticket'] ?? 0, $p['avg_ticket'] ?? 0), self::PESOS],
            ['Ventas de productos (subtotal)', $this->cifra($t['subtotal'] ?? 0, $p['subtotal'] ?? 0), self::PESOS],
            ['Domicilios cobrados', $this->cifra($t['delivery_fees'] ?? 0, $p['delivery_fees'] ?? 0), self::PESOS],
            ['Reparto a domiciliarios (pedidos viejos)', $this->cifra($t['courier_earnings'] ?? 0, $p['courier_earnings'] ?? 0), self::PESOS],
            ['Descuentos', $this->cifra($t['discounts'] ?? 0, $p['discounts'] ?? 0), self::PESOS],
            ['Neto para los negocios', $this->cifra($t['business_net'] ?? 0, $p['business_net'] ?? 0), self::PESOS],
            ['Para VeciPa\'Ya', $this->cifra($t['platform_net'] ?? 0, $p['platform_net'] ?? 0), self::PESOS],
            ['Ventas de mostrador', $this->cifra($r['pos']['revenue'] ?? 0, $r['pos']['revenue_prev'] ?? 0), self::PESOS],
        ]);
        $this->fila();

        $this->seccion('Por canal');
        $this->tabla(
            ['Canal', 'Pedidos', 'Ventas'],
            array_map(fn ($c) => [$c['label'], $c['orders'], $c['revenue']], $r['channels'] ?? []),
            [1 => self::ENTERO, 2 => self::PESOS],
        );
        $this->fila();

        $this->seccion('Día a día');
        $this->tabla(
            ['Día', 'Pedidos', 'Ingresos de la app', 'Domicilios', 'Mostrador'],
            array_map(fn ($d) => [$d['date'], $d['orders'], $d['revenue'], $d['delivery'], $d['pos_revenue']], $r['series'] ?? []),
            [1 => self::ENTERO, 2 => self::PESOS, 3 => self::PESOS, 4 => self::PESOS],
        );
    }
}
