<?php

declare(strict_types=1);

namespace App\Exports\Reportes\Hojas;

class HojaConjuntos extends HojaDelPanel
{
    public function title(): string
    {
        return 'Por conjunto';
    }

    protected function encabezado(): string
    {
        return 'Reporte por conjunto';
    }

    protected function columnas(): array
    {
        return ['A' => 36, 'B' => 14, 'C' => 14, 'D' => 16, 'E' => 16, 'F' => 14];
    }

    protected function cuerpo(): void
    {
        $r = $this->datosDe('complexes');
        $this->lectura($r);

        $this->seccion('Conjuntos');
        $this->tabla(
            ['Conjunto', 'Entregas', 'Compradores', 'Comisión', 'Domicilios', 'Entre vecinos'],
            array_map(fn ($c) => [
                $c['name'], $c['delivered'], $c['buyers'], $c['commission'], $c['delivery_revenue'], $c['between_neighbors'] ?? 0,
            ], $r['complexes'] ?? []),
            [1 => self::ENTERO, 2 => self::ENTERO, 3 => self::PESOS, 4 => self::PESOS, 5 => self::ENTERO],
        );
    }
}
