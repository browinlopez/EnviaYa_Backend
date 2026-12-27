<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\CerrarElDiaRequest;
use App\Services\Negocios\AdministradorDeLaTienda;
use App\Services\Negocios\CierresDeLaTienda;
use Illuminate\Http\JsonResponse;

/** POST negocio/cierre-del-dia/cerrar — guarda la foto del día cuando ya terminó el horario. */
class CerrarElDiaController extends Controller
{
    public function __invoke(CerrarElDiaRequest $request, CierresDeLaTienda $cierres): JsonResponse
    {
        $datos = $request->validated();

        return response()->json($cierres->cerrar(
            (int) $request->attributes->get('busines_id'),
            (int) AdministradorDeLaTienda::quien($request)?->getKey(),
            isset($datos['contado']) ? (float) $datos['contado'] : null,
            $datos['nota'] ?? null,
        ), 201);
    }
}
