<?php

declare(strict_types=1);

namespace App\Services\Reportes;

use App\Services\GeneradorDeReportes;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Dompdf\Options;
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
        $html = view('documentos.informe-del-panel', ['d' => $datos])->render();

        $opciones = new Options;
        $opciones->set('defaultFont', 'DejaVu Sans');
        // Sin red: el logo va embebido y el documento sale igual en cualquier servidor.
        $opciones->set('isRemoteEnabled', false);
        $opciones->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($opciones);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('letter', 'portrait');
        $dompdf->render();

        // El total de páginas solo se conoce al final: por eso va en el lienzo y no en el HTML.
        $lienzo = $dompdf->getCanvas();
        $letra = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $lienzo->page_text(
            $lienzo->get_width() - 92,
            $lienzo->get_height() - 30,
            'Página {PAGE_NUM} de {PAGE_COUNT}',
            $letra,
            7,
            [0.54, 0.53, 0.64],
        );

        return (string) $dompdf->output();
    }
}
