<?php

declare(strict_types=1);

namespace App\Exports\Conjunto;

use App\Exports\Conjunto\Hojas\HojaSuelta;
use App\Services\Conjuntos\CoeficientesDelConjunto;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

// Con filas malas sale para corregir; sin ellas, la plantilla vacía con su explicación.
class PlantillaDeCoeficientes implements WithMultipleSheets
{
    /** @param  list<array<string, mixed>>  $errores */
    public function __construct(private readonly array $errores = []) {}

    /** @return list<HojaSuelta> */
    public function sheets(): array
    {
        $titulos = array_map(ucfirst(...), CoeficientesDelConjunto::COLUMNAS);
        if ($this->errores !== []) {
            return [new HojaSuelta('Coeficientes', [[...$titulos, 'Fila', 'Motivo'], ...array_map(fn ($e) => [
                ...array_map(fn ($c) => (string) ($e[$c] ?? ''), CoeficientesDelConjunto::COLUMNAS), (string) $e['fila'], (string) $e['motivo'],
            ], $this->errores)])];
        }

        return [new HojaSuelta('Coeficientes', [$titulos]), new HojaSuelta('Cómo llenarla', [
            ['Columna', 'Qué va', 'Ejemplo'],
            ['Torre', 'El número o la letra de la torre', '2'],
            ['Apartamento', 'El número del apartamento', '302'],
            ['Coeficiente', 'El del reglamento, en porcentaje', '1,25'],
            ['', '', ''],
            ['Una fila por apartamento. Entre todos deben sumar 100.', '', ''],
        ])];
    }
}
