<?php

declare(strict_types=1);

namespace App\Exports\Personas;

use App\Exports\Inversionista\Hojas\HojaDelInforme;

// La copia de los datos de una persona, con el membrete de los informes: una tabla por sección.
class CopiaDeLosDatosExport extends HojaDelInforme
{
    /** @param  array{nombre: string, secciones: list<array{titulo: string, cabecera: list<string>, filas: list<list<mixed>>, pesos: list<int>}>}  $copia */
    public function __construct(private readonly array $copia)
    {
        parent::__construct(['generado' => now('America/Bogota')->toIso8601String()]);
    }

    public function title(): string
    {
        return 'Tus datos';
    }

    protected function documento(): string
    {
        return 'Copia de tus datos';
    }

    protected function encabezado(): string
    {
        return 'Lo que VeciPa\'Ya guarda de '.$this->copia['nombre'];
    }

    protected function alcance(): string
    {
        return 'Ley 1581 de 2012: derecho a conocer tus datos personales';
    }

    protected function pie(): string
    {
        return 'No incluye tu contraseña ni tus claves de acceso: se guardan cifradas y nadie puede leerlas';
    }

    protected function columnas(): array
    {
        return ['A' => 30, 'B' => 30, 'C' => 30, 'D' => 18, 'E' => 18, 'F' => 16, 'G' => 14, 'H' => 14, 'I' => 14];
    }

    protected function cuerpo(): void
    {
        foreach ($this->copia['secciones'] as $s) {
            $this->seccion($s['titulo']);
            $this->tabla($s['cabecera'], $s['filas'], array_fill_keys($s['pesos'], self::PESOS));
            $this->fila();
        }
    }
}
