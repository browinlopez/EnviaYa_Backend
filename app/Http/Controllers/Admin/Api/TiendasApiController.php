<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SupervisionDeTiendasRequest;
use App\Queries\Admin\SupervisionDeLasTiendas;
use App\Services\CierreDelDia;
use App\Services\Inventario\KardexDelInventario;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Inventario y caja de las tiendas vistos desde el panel: consulta, nunca mueve saldo ni plata.
class TiendasApiController extends Controller
{
    public function __construct(private readonly SupervisionDeLasTiendas $tiendas) {}

    public function inventario(): JsonResponse
    {
        return response()->json(['data' => $this->tiendas->inventario()]);
    }

    public function negativos(SupervisionDeTiendasRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->tiendas->negativos($request->integer('business_id') ?: null)]);
    }

    public function traslados(SupervisionDeTiendasRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->tiendas->traslados(
            $request->input('estado'), $request->integer('business_id') ?: null,
        )]);
    }

    public function cajas(SupervisionDeTiendasRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->tiendas->sesionesDeCaja(
            $request->integer('business_id') ?: null, $request->boolean('abiertas'),
        )]);
    }

    public function existencias(SupervisionDeTiendasRequest $request, int $id, KardexDelInventario $kardex): JsonResponse
    {
        $this->existe($id);

        return response()->json($kardex->existencias($id, $request->only(['q', 'filtro', 'pagina', 'por_pagina'])));
    }

    public function movimientos(SupervisionDeTiendasRequest $request, int $id, KardexDelInventario $kardex): JsonResponse
    {
        $this->existe($id);

        return response()->json($kardex->movimientos($id,
            $request->only(['producto', 'tipo', 'desde', 'hasta', 'pagina', 'por_pagina'])));
    }

    // El mismo Cierre que ve la tienda, del día que se pida (hoy si no se dice).
    public function cierre(SupervisionDeTiendasRequest $request, int $id, CierreDelDia $cierre): JsonResponse
    {
        $this->existe($id);
        $dia = Carbon::parse($request->input('fecha') ?? now('America/Bogota')->toDateString(), 'America/Bogota');

        return response()->json(['data' => $cierre->de($id, $dia)]);
    }

    private function existe(int $id): void
    {
        abort_unless(DB::table('businesses')->where('id', $id)->exists(), 404, 'Negocio no encontrado.');
    }
}
