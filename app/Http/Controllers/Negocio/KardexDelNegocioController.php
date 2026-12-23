<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Negocio\Concerns\RespuestasDeInventario;
use App\Http\Requests\Negocio\Inventario\AjusteManual;
use App\Http\Requests\Negocio\Inventario\FiltroDeExistencias;
use App\Http\Requests\Negocio\Inventario\FiltroDeMovimientos;
use App\Services\Inventario\KardexDelInventario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Existencias, kardex y ajustes con motivo: como el conteo, no dependen de ningún interruptor.
class KardexDelNegocioController extends Controller
{
    use RespuestasDeInventario;

    public function __construct(private readonly KardexDelInventario $kardex) {}

    public function existencias(FiltroDeExistencias $request): JsonResponse
    {
        return response()->json($this->kardex->existencias($this->negocio($request), $request->validated()));
    }

    public function movimientos(FiltroDeMovimientos $request): JsonResponse
    {
        return response()->json($this->kardex->movimientos($this->negocio($request), $request->validated()));
    }

    public function ajustar(AjusteManual $request): JsonResponse
    {
        return $this->responder(function () use ($request) {
            $d = $request->validated();
            $r = $this->kardex->ajustarManual($this->negocio($request), (int) $d['products_id'], $d['direccion'],
                (float) $d['cantidad'], $d['motivo'], $d['nota'] ?? null, $d['clave'], $request->user()?->getKey());

            return response()->json($r + ['message' => $r['repetido'] ? 'Ese ajuste ya estaba registrado.' : 'Ajuste registrado.'],
                $r['repetido'] ? 200 : 201);
        });
    }

    private function negocio(Request $request): int
    {
        return (int) $request->attributes->get('busines_id');
    }
}
