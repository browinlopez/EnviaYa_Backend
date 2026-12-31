<?php

declare(strict_types=1);

namespace App\Exports\Conjunto;

use App\Exports\Conjunto\Hojas\HojaSuelta;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

// Lo que se le pasa al contador: el resumen, cada movimiento y cómo va el presupuesto.
class InformeContableExport implements WithMultipleSheets
{
    /** @param  array<string, mixed>  $d  lo que arma ContabilidadDelConjunto::paraElInforme */
    public function __construct(private readonly array $d) {}

    /** @return list<HojaSuelta> */
    public function sheets(): array
    {
        $r = $this->d['resumen'];
        $de = fn (string $tipo, array $filas) => array_map(fn ($f) => [$tipo, $f['name'], $f['total']], $filas);

        return [
            new HojaSuelta('Resumen', [
                ['Tipo', 'Categoría', 'Valor'], ...$de('Ingreso', $r['ingresos']), ...$de('Gasto', $r['gastos']),
                ['Total', 'Ingresos', $r['entro']], ['Total', 'Gastos', $r['salio']], ['Total', 'Diferencia', $r['queda']],
            ]),
            new HojaSuelta('Movimientos', [
                ['Fecha', 'Tipo', 'Categoría', 'Descripción', 'Proveedor', 'Valor'],
                ...array_map(fn ($m) => [$m['happened_on'], ucfirst($m['kind']), $m['category'], $m['description'], $m['supplier'] ?? '', $m['amount']], $this->d['movimientos']),
            ]),
            new HojaSuelta('Presupuesto '.$this->d['mes']->year, [
                ['Categoría', 'Presupuesto del año', 'Gastado', 'Queda'],
                ...array_map(fn ($p) => [$p['name'], $p['presupuesto'], $p['gastado'], $p['presupuesto'] - $p['gastado']], $this->d['presupuesto']),
            ]),
        ];
    }
}
