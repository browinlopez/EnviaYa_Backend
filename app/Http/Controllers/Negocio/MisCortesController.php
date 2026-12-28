<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\CortesDelNegocioRequest;
use App\Queries\CortesDeLaTienda;
use App\Support\RangoDeFechas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Mis pagos de VeciPa'Ya: lo que la tienda vendió por la app, lo que se le giró y lo que debe.
class MisCortesController extends Controller
{
    public function index(CortesDelNegocioRequest $request): JsonResponse
    {
        $datos = $request->validated();

        return response()->json(CortesDeLaTienda::de(
            (int) $request->attributes->get('busines_id'),
            RangoDeFechas::delPanel($request),
            (int) ($datos['pagina'] ?? 1),
            (int) ($datos['por_pagina'] ?? 20),
        ));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $corte = CortesDeLaTienda::uno((int) $request->attributes->get('busines_id'), $id);

        // Uno de otra tienda responde igual que uno que no existe.
        abort_if($corte === null, 404, 'Ese corte no existe.');

        return response()->json($corte);
    }
}
