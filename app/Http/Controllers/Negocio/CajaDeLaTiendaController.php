<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\CerrarCajaRequest;
use App\Services\Ventas\ArqueoDeCaja;
use App\Support\ErrorParaElCliente;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

// El botón «Cerrar caja» de la app del dueño: cuánto debería haber y cuánto contó.
class CajaDeLaTiendaController extends Controller
{
    public function __construct(private readonly ArqueoDeCaja $arqueo) {}

    public function estado(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->arqueo->estado((int) $request->attributes->get('busines_id'))]);
    }

    public function cerrar(CerrarCajaRequest $request): JsonResponse
    {
        $datos = $request->validated();

        try {
            $cierre = $this->arqueo->cerrar(
                (int) $request->attributes->get('busines_id'), (int) $request->user()?->getKey(),
                (float) $datos['contado'], $datos['notas'] ?? null,
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => ErrorParaElCliente::mensaje($e)], 422);
        }

        return response()->json(['message' => 'Caja cerrada.', 'data' => $cierre]);
    }
}
