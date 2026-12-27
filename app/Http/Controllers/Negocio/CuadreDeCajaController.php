<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\CuadreDeCajaRequest;
use App\Services\CuadreDeCaja;
use App\Services\Negocios\AdministradorDeLaTienda;
use Illuminate\Http\JsonResponse;

/** POST negocio/cierre-del-dia/cuadre — el tendero cuenta la caja de hoy sin ver lo esperado. */
class CuadreDeCajaController extends Controller
{
    public function __invoke(CuadreDeCajaRequest $request, CuadreDeCaja $cuadre): JsonResponse
    {
        $datos = $request->validated();

        return response()->json($cuadre->contar(
            (int) $request->attributes->get('busines_id'),
            (int) AdministradorDeLaTienda::quien($request)?->getKey(),
            (float) $datos['contado'],
            $datos['nota'] ?? null,
        ), 201);
    }
}
