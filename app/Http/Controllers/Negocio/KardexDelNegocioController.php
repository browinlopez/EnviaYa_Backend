<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Negocio\Concerns\RespuestasDeInventario;
use App\Http\Requests\Negocio\Inventario\AjusteManual;
use App\Http\Requests\Negocio\Inventario\FiltroDeExistencias;
use App\Http\Requests\Negocio\Inventario\FiltroDeMovimientos;
use App\Services\Inventario\KardexDelInventario;
use App\Support\PaginaOpcional;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Existencias, kardex y ajustes con motivo: como el conteo, no dependen de ningún interruptor.
class KardexDelNegocioController extends Controller
{
    use RespuestasDeInventario;

    public function __construct(private readonly KardexDelInventario $kardex) {}

    public function existencias(FiltroDeExistencias $request): JsonResponse
    {
        if (! PaginaOpcional::pideTanda($request)) {
            return response()->json($this->kardex->existencias($this->negocio($request), $request->validated()));
        }

        $r = $this->kardex->existencias($this->negocio($request), $this->conPaginaComun($request, $request->validated()));

        return response()->json(['data' => $r['existencias'], 'meta' => PaginaOpcional::metaDePagina($r['pagina'], $r['por_pagina'], $r['total']),
            'totales' => $r['totales']]);
    }

    public function movimientos(FiltroDeMovimientos $request): JsonResponse
    {
        if (! PaginaOpcional::pideTanda($request)) {
            return response()->json($this->kardex->movimientos($this->negocio($request), $request->validated()));
        }

        $r = $this->kardex->movimientos($this->negocio($request), $this->conPaginaComun($request, $request->validated()));

        return response()->json(['data' => $r['movimientos'], 'meta' => PaginaOpcional::metaDePagina($r['pagina'], $r['por_pagina'], $r['total'])]);
    }

    // La forma común de paginar (`per_page`/`page`) traducida a la que ya entiende el kárdex.
    /**
     * @param  array<string, mixed>  $filtros
     * @return array<string, mixed>
     */
    private function conPaginaComun(Request $request, array $filtros): array
    {
        return ['pagina' => PaginaOpcional::numero($request), 'por_pagina' => PaginaOpcional::tamano($request)] + $filtros;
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
