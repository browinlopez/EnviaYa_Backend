<?php

declare(strict_types=1);

namespace App\Exports\Conjunto;

use App\Exports\Conjunto\Hojas\HojaSuelta;
use App\Imports\FilasDeCartera;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

// Las filas malas con su motivo: se corrigen aquí mismo y el archivo se vuelve a subir.
class FilasPorCorregir implements WithMultipleSheets
{
    /** @param  list<array<string, mixed>>  $errores */
    public function __construct(private readonly array $errores) {}

    /** @return list<HojaSuelta> */
    public function sheets(): array
    {
        return [new HojaSuelta('Cartera', [
            [...array_map(ucfirst(...), FilasDeCartera::COLUMNAS), 'Fila', 'Motivo'],
            ...array_map(fn ($e) => [
                ...array_map(fn ($c) => (string) ($e[$c] ?? ''), FilasDeCartera::COLUMNAS), (string) $e['fila'], (string) $e['motivo'],
            ], $this->errores),
        ])];
    }
}
