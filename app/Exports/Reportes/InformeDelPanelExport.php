<?php

declare(strict_types=1);

namespace App\Exports\Reportes;

use App\Exports\Reportes\Hojas\HojaComercial;
use App\Exports\Reportes\Hojas\HojaConjuntos;
use App\Exports\Reportes\Hojas\HojaFinanciera;
use App\Exports\Reportes\Hojas\HojaNegocios;
use App\Exports\Reportes\Hojas\HojaOperacional;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithProperties;
use Maatwebsite\Excel\Events\BeforeWriting;

/** El informe del panel en Excel: una hoja por reporte pedido, con el membrete de la marca. */
class InformeDelPanelExport implements WithEvents, WithMultipleSheets, WithProperties
{
    private const HOJAS = [
        'financial' => HojaFinanciera::class,
        'commercial' => HojaComercial::class,
        'operational' => HojaOperacional::class,
        'businesses' => HojaNegocios::class,
        'complexes' => HojaConjuntos::class,
    ];

    public function __construct(private array $datos) {}

    public function sheets(): array
    {
        return array_map(
            fn (string $clave) => new (self::HOJAS[$clave])($this->datos),
            array_keys($this->datos['secciones']),
        );
    }

    public function properties(): array
    {
        $p = $this->datos['periodo'];

        return [
            'creator' => "VeciPa'Ya",
            'title' => $this->datos['titulo'],
            'subject' => $p['desde'].' a '.$p['hasta'],
            'company' => "VeciPa'Ya",
        ];
    }

    public function registerEvents(): array
    {
        return [
            BeforeWriting::class => fn (BeforeWriting $e) => $e->writer->getDelegate()->setActiveSheetIndex(0),
        ];
    }
}
