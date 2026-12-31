<?php

declare(strict_types=1);

namespace App\Exports\Conjunto;

use App\Exports\Conjunto\Hojas\HojaSuelta;
use App\Imports\FilasDeCartera;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

// La primera hoja va vacía: un ejemplo ahí terminaría cargado como deuda de alguien.
class PlantillaDeCartera implements WithMultipleSheets
{
    /** @return list<HojaSuelta> */
    public function sheets(): array
    {
        return [
            new HojaSuelta('Cartera', [array_map(ucfirst(...), FilasDeCartera::COLUMNAS)]),
            new HojaSuelta('Cómo llenarla', [
                ['Columna', 'Qué va', 'Ejemplo'],
                ['Torre', 'El número o la letra de la torre', '2'],
                ['Apartamento', 'El número del apartamento', '302'],
                ['Concepto', 'Qué se debe', 'Administración'],
                ['Periodo', 'El mes de ese cobro', '2026-12'],
                ['Saldo', 'Lo que falta por pagar, en pesos. Pon 0 si está al día', '250000'],
                ['', '', ''],
                ['Una fila por cada concepto y mes. No repitas filas ni dejes fórmulas.', '', ''],
                ['No escribas nombres, cédulas ni teléfonos: el archivo no los necesita.', '', ''],
            ]),
        ];
    }
}
