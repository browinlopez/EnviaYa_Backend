<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Negocio\Concerns\RespuestasDeInventario;
use App\Http\Requests\Negocio\Inventario\AnotarConteo;
use App\Services\Inventario\ConteoDeExistencias;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// El conteo no depende de ningún interruptor: es como la tienda carga o corrige sus existencias.
class ConteoDelNegocioController extends Controller
{
    use RespuestasDeInventario;

    public function __construct(private readonly ConteoDeExistencias $conteo) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['conteos' => $this->conteo->lista($this->negocio($request))]);
    }

    public function abrir(Request $request): JsonResponse
    {
        $n = $this->negocio($request);

        return response()->json(['conteo' => $this->conteo->ver($n, $this->conteo->abrir($n, $request->user()?->getKey()))], 201);
    }

    public function ver(Request $request, int $id): JsonResponse
    {
        return $this->responder(fn () => response()->json(['conteo' => $this->conteo->ver($this->negocio($request), $id)]));
    }

    public function anotar(AnotarConteo $request, int $id): JsonResponse
    {
        return $this->responder(function () use ($request, $id) {
            $d = $request->validated();
            $this->conteo->anotar($this->negocio($request), $id, (int) $d['products_id'], (float) $d['contado'], $d['nota'] ?? null);

            return response()->json(['conteo' => $this->conteo->ver($this->negocio($request), $id)]);
        });
    }

    public function quitar(Request $request, int $id, int $producto): JsonResponse
    {
        return $this->responder(function () use ($request, $id, $producto) {
            $this->conteo->quitar($this->negocio($request), $id, $producto);

            return response()->json(['conteo' => $this->conteo->ver($this->negocio($request), $id)]);
        });
    }

    public function cancelar(Request $request, int $id): JsonResponse
    {
        return $this->responder(function () use ($request, $id) {
            $this->conteo->cancelar($this->negocio($request), $id);

            return response()->json(['message' => 'Conteo cancelado.']);
        });
    }

    public function aprobar(Request $request, int $id): JsonResponse
    {
        return $this->responder(function () use ($request, $id) {
            $ajustados = $this->conteo->aprobar($this->negocio($request), $id, (int) $request->user()->getKey());

            return response()->json(['ajustados' => $ajustados, 'conteo' => $this->conteo->ver($this->negocio($request), $id),
                'message' => $ajustados === 1 ? 'Listo: se ajustó 1 producto.' : "Listo: se ajustaron {$ajustados} productos."]);
        });
    }

    private function negocio(Request $request): int
    {
        return (int) $request->attributes->get('busines_id');
    }
}
