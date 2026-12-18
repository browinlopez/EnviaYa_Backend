<?php

declare(strict_types=1);

namespace App\Exports\Reportes\Hojas;

use App\Exports\Inversionista\Hojas\HojaDelInforme;
use App\Services\Reportes\InformeDelPanel;
use App\Services\Reportes\LecturaDelReporte;

/** Las hojas del informe del panel: el mismo membrete del de inversionistas, con su título. */
abstract class HojaDelPanel extends HojaDelInforme
{
    protected function documento(): string
    {
        return $this->d['titulo'];
    }

    protected function pie(): string
    {
        return "Uso interno del equipo de VeciPa'Ya";
    }

    protected function alcance(): string
    {
        return InformeDelPanel::alcance($this->d);
    }

    // El panel siempre muestra la plata: el interruptor es solo del informe de inversionistas.
    protected function conPlata(): bool
    {
        return true;
    }

    protected function datosDe(string $clave): array
    {
        return $this->d['secciones'][$clave] ?? [];
    }

    /** «Lo que dicen las cifras» como lista bajo su título. */
    protected function lectura(array $r): void
    {
        if (empty($r['lectura'])) {
            return;
        }
        $this->seccion('Lo que dicen las cifras');
        $signo = ['bien' => '▲', 'mal' => '▼', 'ojo' => '!', 'info' => '•'];
        foreach ($r['lectura'] as $f) {
            $this->fila([($signo[$f['tono']] ?? '•').' '.$f['texto']]);
        }
        $this->fila();
    }

    /** Una cifra para `cifras()`: valor, anterior y variación en puntos. */
    protected function cifra(mixed $actual, mixed $anterior): array
    {
        return [
            'valor' => $actual,
            'anterior' => $anterior,
            'variacion' => LecturaDelReporte::variacion($actual, $anterior),
        ];
    }
}
