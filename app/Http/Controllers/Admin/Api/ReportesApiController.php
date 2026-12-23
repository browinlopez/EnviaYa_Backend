<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Exports\Reportes\InformeDelPanelExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\InformeDelPanelRequest;
use App\Mail\InformeDelPanelMail;
use App\Queries\ProspectosDelPanel;
use App\Services\GeneradorDeReportes;
use App\Services\Reportes\CohortesDeClientes;
use App\Services\Reportes\InformeDelPanel;
use App\Services\Reportes\LecturaDelReporte;
use App\Services\Reportes\MetasDelMes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

class ReportesApiController extends Controller
{
    public function __construct(
        private readonly GeneradorDeReportes $reportes,
    ) {}

    /**
     * EL DESGLOSE POR NEGOCIO DE UNA CIFRA.
     *
     * Las tarjetas del panel eran callejones sin salida: decían "ingresos
     * $3,3 M" y la única forma de saber de dónde salían era cambiar de pestaña
     * y volver a leerlo todo. Ahora se pulsan y esto responde qué negocio
     * aporta cuánto, con los MISMOS filtros y la misma ventana — si no, el
     * desglose no sumaría lo que dice la tarjeta y sería peor que no tenerlo.
     *
     * Reutiliza `reportePorNegocio`, que ya calcula todo esto: lo único que
     * cambia es por qué columna se ordena.
     */
    public function desglose(Request $request)
    {
        $ventana = $this->reportes->ventanaDelReporte($request);
        $filtros = $this->reportes->filtrosDelReporte($request);

        $metrica = $request->query('metric', 'revenue');

        $columnas = [
            'revenue' => 'revenue',
            'orders' => 'orders',
            'delivered' => 'delivered',
            'cancelled' => 'cancelled',
            'avg_ticket' => 'avg_ticket',
            'buyers' => 'buyers',
        ];

        if (! isset($columnas[$metrica])) {
            return response()->json([
                'message' => 'Esa cifra no tiene desglose por negocio.',
                'metrics' => array_keys($columnas),
            ], 404);
        }

        $datos = $this->reportes->reportePorNegocio($ventana, $filtros);

        return response()->json([
            'metric' => $metrica,
            'period' => [
                'from' => $ventana['desde']->toDateString(),
                'to' => $ventana['hasta']->toDateString(),
            ],
            'filters' => $this->reportes->filtrosLegibles($filtros),
            'businesses' => collect($datos['businesses'])
                ->sortByDesc($columnas[$metrica])
                ->values(),
        ]);
    }

    public function report(Request $request, string $kind)
    {
        $ventana = $this->reportes->ventanaDelReporte($request);
        $filtros = $this->reportes->filtrosDelReporte($request);

        $datos = match ($kind) {
            'financial' => $this->reportes->reporteFinanciero($ventana, $filtros),
            'commercial' => $this->reportes->reporteComercial($ventana, $filtros) + [
                'captacion' => app(ProspectosDelPanel::class)->paraElReporte($ventana['desde'], $ventana['hasta']),
            ],
            'operational' => $this->reportes->reporteOperacional($ventana, $filtros),
            'businesses' => $this->reportes->reportePorNegocio($ventana, $filtros),
            'complexes' => $this->reportes->reportePorConjunto($ventana, $filtros),
            default => null,
        };

        if ($datos === null) {
            return response()->json(['message' => 'Tipo de reporte no válido.'], 404);
        }

        return response()->json($datos + [
            // Las conclusiones del periodo: las mismas frases que lleva el informe en PDF.
            'lectura' => LecturaDelReporte::de($kind, $datos),
            'period' => [
                'from' => $ventana['desde']->toDateString(),
                'to' => $ventana['hasta']->toDateString(),
                'days' => $ventana['dias'],
                'previous' => [
                    'from' => $ventana['desde_antes']->toDateString(),
                    'to' => $ventana['hasta_antes']->toDateString(),
                ],
            ],
            'filters' => $this->reportes->filtrosLegibles($filtros),
        ]);
    }

    /** El informe con la marca, de una pestaña o de las cinco, en PDF o en Excel. */
    public function informe(InformeDelPanelRequest $request, InformeDelPanel $informe): Response
    {
        $datos = $informe->datos($request, $request->secciones());

        if ($request->validated('formato') === 'pdf') {
            return response($informe->pdf($datos), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$informe->nombre($datos, 'pdf').'"',
            ]);
        }

        return Excel::download(new InformeDelPanelExport($datos), $informe->nombre($datos, 'xlsx'));
    }

    /** Manda el informe con el archivo adjunto; el registro guarda quién lo mandó y a quién. */
    public function enviarInforme(InformeDelPanelRequest $request, InformeDelPanel $informe): JsonResponse
    {
        $datos = $informe->datos($request, $request->secciones());
        $formato = (string) $request->validated('formato');
        $archivo = $formato === 'pdf'
            ? $informe->pdf($datos)
            : Excel::raw(new InformeDelPanelExport($datos), \Maatwebsite\Excel\Excel::XLSX);
        $tipo = $formato === 'pdf'
            ? 'application/pdf'
            : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        $para = array_values(array_unique(array_map('mb_strtolower', (array) $request->validated('para'))));

        Mail::to($para)->send(new InformeDelPanelMail(
            $datos,
            $archivo,
            $informe->nombre($datos, $formato),
            $tipo,
            (string) ($request->user()->name ?? 'El equipo'),
            $request->validated('nota'),
        ));

        Log::info('Informe del panel enviado por correo', [
            'user_id' => $request->user()->getKey(),
            'para' => $para,
            'titulo' => $datos['titulo'],
            'formato' => $formato,
        ]);

        return response()->json(['sent_to' => $para]);
    }

    /** Las metas del mes con su avance y proyección; vacío si nadie las definió en Ajustes. */
    public function metas(MetasDelMes $metas): JsonResponse
    {
        return response()->json($metas->calcular());
    }

    /** Clientes por mes de primera compra y qué parte volvió en los meses siguientes. */
    public function cohortes(CohortesDeClientes $cohortes): JsonResponse
    {
        return response()->json($cohortes->calcular());
    }
}
