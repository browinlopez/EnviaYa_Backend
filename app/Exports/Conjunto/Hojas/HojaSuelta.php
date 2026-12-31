<?php

declare(strict_types=1);

namespace App\Exports\Conjunto\Hojas;

use App\Exports\Compartido\SinFormulas;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

// Una tabla con sus títulos en la fila 1 y sin membrete: sirve para volverla a subir.
class HojaSuelta extends SinFormulas implements FromArray, ShouldAutoSize, WithStrictNullComparison, WithStyles, WithTitle
{
    /** @param  list<list<string|int|float>>  $filas */
    public function __construct(private readonly string $titulo, private readonly array $filas) {}

    public function title(): string
    {
        return $this->titulo;
    }

    /** @return list<list<string|int|float>> */
    public function array(): array
    {
        return $this->filas;
    }

    /** @return array<int, array<string, mixed>> */
    public function styles(Worksheet $sheet): array
    {
        return [1 => ['font' => ['bold' => true]]];
    }
}
