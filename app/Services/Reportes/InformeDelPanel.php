<?php

declare(strict_types=1);

namespace App\Services\Reportes;

use App\Services\GeneradorDeReportes;
use App\Support\PdfDeMarca;
use Carbon\Carbon;
use Illuminate\Http\Request;

// El informe del panel con la marca; usa la misma ventana y filtros de la pantalla.
class InformeDelPanel
{
    public const SECCIONES = [
        'financial' => 'Financiero',
        'commercial' => 'Comercial',
        'operational' => 'Operacional',
        'businesses' => 'Por negocio',
        'complexes' => 'Por conjunto',
    ];

    public function __construct(private GeneradorDeReportes $reportes) {}

    /** @param  list<string>  $secciones */
    public function datos(Request $request, array $secciones): array
    {
        $v = $this->reportes->ventanaDelReporte($request);
        $f = $this->reportes->filtrosDelReporte($request);

        $partes = [];
        foreach ($secciones as $s) {
            $datos = match ($s) {
                'financial' => $this->reportes->reporteFinanciero($v, $f),
                'commercial' => $this->reportes->reporteComercial($v, $f),
                'operational' => $this->reportes->reporteOperacional($v, $f),
                'businesses' => $this->reportes->reportePorNegocio($v, $f),
                'complexes' => $this->reportes->reportePorConjunto($v, $f),
                default => throw new \InvalidArgumentException("Sección de informe desconocida: {$s}"),
            };
            // Filas de consulta y colecciones a arreglos simples: la plantilla y el Excel leen claves.
            $datos = json_decode((string) json_encode($datos), true);
            $partes[$s] = $datos + ['lectura' => LecturaDelReporte::de($s, $datos)];
        }

        return [
            'secciones' => $partes,
            'periodo' => [
                'desde' => $v['desde']->toDateString(),
                'hasta' => $v['hasta']->toDateString(),
                'desde_anterior' => $v['desde_antes']->toDateString(),
                'hasta_anterior' => $v['hasta_antes']->toDateString(),
            ],
            'filtros' => $this->reportes->filtrosLegibles($f),
            'generado' => Carbon::now()->toIso8601String(),
            'titulo' => count($secciones) === 1
                ? 'Reporte '.mb_strtolower(self::SECCIONES[$secciones[0]])
                : 'Informe de la operación',
        ];
    }

    /** «reporte-financiero-2026-11-01-a-2026-11-30.pdf». */
    public function nombre(array $datos, string $extension): string
    {
        $base = str_replace([' ', 'ó', 'é'], ['-', 'o', 'e'], mb_strtolower($datos['titulo']));

        return $base.'-'.$datos['periodo']['desde'].'-a-'.$datos['periodo']['hasta'].'.'.$extension;
    }

    /** «Del 1 nov 2026 al 30 nov 2026 · Municipio: Soledad». */
    public static function alcance(array $datos): string
    {
        $fecha = fn (string $x) => Carbon::parse($x)->locale('es')->isoFormat('D MMM YYYY');
        $p = $datos['periodo'];
        $partes = ['Del '.$fecha($p['desde']).' al '.$fecha($p['hasta'])];
        foreach ($datos['filtros'] as $filtro) {
            $partes[] = $filtro['label'].': '.$filtro['value'];
        }

        return implode(' · ', $partes);
    }

    public function pdf(array $datos): string
    {
        $dia = Carbon::parse($datos['generado'])->locale('es')->isoFormat('D [de] MMMM [de] YYYY');

        return PdfDeMarca::generar(
            fn (array $paginas) => view('documentos.informe-del-panel', ['d' => $datos, 'paginas' => $paginas])->render(),
            pie: "VeciPa'Ya · {$datos['titulo']} · {$dia}",
            conPortada: true,
        );
    }
}
