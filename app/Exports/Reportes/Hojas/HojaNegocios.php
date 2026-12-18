<?php

declare(strict_types=1);

namespace App\Exports\Reportes\Hojas;

class HojaNegocios extends HojaDelPanel
{
    public function title(): string
    {
        return 'Por negocio';
    }

    protected function encabezado(): string
    {
        return 'Reporte por negocio';
    }

    protected function columnas(): array
    {
        return ['A' => 34, 'B' => 18, 'C' => 18, 'D' => 12, 'E' => 12, 'F' => 12, 'G' => 16, 'H' => 14, 'I' => 12, 'J' => 12];
    }

    protected function cuerpo(): void
    {
        $r = $this->datosDe('businesses');
        $this->lectura($r);

        $this->seccion('Negocios');
        $this->tabla(
            ['Negocio', 'Municipio', 'Tipo', 'Pedidos', 'Entregados', 'Cancelados', 'Ventas', 'Ticket', 'Compradores', '% cancelados'],
            array_map(fn ($b) => [
                $b['name'], $b['municipality'], $b['type_name'], $b['orders'], $b['delivered'], $b['cancelled'],
                $b['revenue'], $b['avg_ticket'], $b['buyers'], $this->pct($b['cancel_rate']),
            ], $r['businesses'] ?? []),
            [3 => self::ENTERO, 4 => self::ENTERO, 5 => self::ENTERO, 6 => self::PESOS, 7 => self::PESOS, 8 => self::ENTERO, 9 => self::PORCENTAJE],
        );
    }
}
