<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\CierresDelNegocioRequest;
use App\Services\Negocios\CierresDeLaTienda;
use App\Services\Negocios\DocumentosDelCierre;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/** Los cierres guardados de la tienda: solo el dueño los revisa (la ruta lo exige). */
class CierresDelNegocioController extends Controller
{
    public function index(CierresDelNegocioRequest $request, CierresDeLaTienda $cierres): JsonResponse
    {
        [$desde, $hasta] = self::periodo($request);

        return response()->json(['data' => $cierres->historial(self::negocio($request), $desde, $hasta)]);
    }

    public function show(CierresDelNegocioRequest $request, int $id, CierresDeLaTienda $cierres): JsonResponse
    {
        $detalle = $cierres->detalle(self::negocio($request), $id);

        return $detalle === null
            ? response()->json(['message' => 'Ese cierre no existe.'], 404)
            : response()->json(['data' => $detalle]);
    }

    public function excel(CierresDelNegocioRequest $request, DocumentosDelCierre $documentos): BinaryFileResponse
    {
        [$desde, $hasta] = self::periodo($request);

        return $documentos->excel(self::negocio($request), $desde, $hasta);
    }

    public function pdf(CierresDelNegocioRequest $request, int $id, DocumentosDelCierre $documentos): Response
    {
        return $documentos->pdf(self::negocio($request), $id)
            ?? response()->json(['message' => 'Ese cierre no existe.'], 404);
    }

    private static function negocio(CierresDelNegocioRequest $request): int
    {
        return (int) $request->attributes->get('busines_id');
    }

    // Hasta hoy y por defecto los últimos 30 días; más de un año no se pide de una vez.
    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    public static function periodo(Request $request): array
    {
        $hoy = CarbonImmutable::now('America/Bogota')->startOfDay();
        $hasta = $request->input('hasta') ? CarbonImmutable::parse($request->input('hasta'), 'America/Bogota') : $hoy;
        $hasta = $hasta->min($hoy);
        $desde = $request->input('desde') ? CarbonImmutable::parse($request->input('desde'), 'America/Bogota') : $hasta->subDays(29);

        return [$desde->max($hasta->subDays(365))->min($hasta), $hasta];
    }
}
