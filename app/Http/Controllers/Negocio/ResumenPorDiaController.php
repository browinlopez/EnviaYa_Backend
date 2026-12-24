<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\ResumenPorDiaRequest;
use App\Queries\PlataDelDia;
use App\Services\Negocios\AdministradorDeLaTienda;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

/** GET negocio/resumen-por-dia?desde=&hasta= — vendido, cobrado, pedidos y por_forma por día. */
class ResumenPorDiaController extends Controller
{
    // El mismo tope del historial: sin él, una fecha vieja recorre la tabla entera.
    private const DIAS_MAXIMOS = 92;

    public function __invoke(ResumenPorDiaRequest $request): JsonResponse
    {
        $datos = $request->validated();
        $hasta = isset($datos['hasta']) ? CarbonImmutable::parse($datos['hasta']) : CarbonImmutable::today();
        $desde = isset($datos['desde']) ? CarbonImmutable::parse($datos['desde']) : $hasta->subDays(29);

        // El administrador ve la plata del día; la semana, el mes y lo anterior son del dueño.
        if (AdministradorDeLaTienda::esAdministrador($request)) {
            $desde = $hasta = CarbonImmutable::today();
        }

        if ($desde->diffInDays($hasta) > self::DIAS_MAXIMOS) {
            $desde = $hasta->subDays(self::DIAS_MAXIMOS);
        }

        return response()->json(PlataDelDia::porDia((int) $request->attributes->get('busines_id'), $desde, $hasta));
    }
}
