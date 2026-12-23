<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Negocio\Concerns\RespuestasDeInventario;
use App\Http\Requests\Negocio\Inventario\CrearTraslado;
use App\Http\Requests\Negocio\Inventario\FiltroDeTraslados;
use App\Http\Requests\Negocio\Inventario\RecibirTraslado;
use App\Services\Inventario\TrasladosEntreTiendas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Traslados entre tiendas del mismo dueño; cada una ve los que salen de ella y los que le llegan.
class TrasladosDelNegocioController extends Controller
{
    use RespuestasDeInventario;

    public function __construct(private readonly TrasladosEntreTiendas $traslados) {}

    public function index(FiltroDeTraslados $request): JsonResponse
    {
        $n = $this->negocio($request);

        return response()->json([
            'traslados' => $this->traslados->lista($n, $request->validated('estado'), $request->validated('direccion')),
            'destinos' => $this->traslados->destinos($n, (int) $request->user()->getKey()),
            'por_recibir' => $this->traslados->porRecibir($n),
        ]);
    }

    public function porRecibir(Request $request): JsonResponse
    {
        return response()->json(['por_recibir' => $this->traslados->porRecibir($this->negocio($request))]);
    }

    public function ver(Request $request, int $id): JsonResponse
    {
        return $this->responder(fn () => response()->json(['traslado' => $this->traslados->ver($this->negocio($request), $id)]));
    }

    public function crear(CrearTraslado $request): JsonResponse
    {
        return $this->responder(function () use ($request) {
            $n = $this->negocio($request);
            $d = $request->validated();
            $r = $this->traslados->enviar($n, (int) $d['destino'], $d['lineas'], $d['nota'] ?? null, $d['clave'] ?? null,
                (int) $request->user()->getKey());

            return response()->json(['traslado' => $this->traslados->ver($n, $r['id']), 'repetido' => $r['repetido'],
                'message' => $r['repetido'] ? 'Ese traslado ya estaba enviado.' : 'Traslado enviado: ya salió de esta tienda.'],
                $r['repetido'] ? 200 : 201);
        });
    }

    public function recibir(RecibirTraslado $request, int $id): JsonResponse
    {
        return $this->responder(function () use ($request, $id) {
            $n = $this->negocio($request);
            $cantidades = null;
            if ($request->has('lineas')) {
                $cantidades = [];
                foreach ($request->validated('lineas') as $l) {
                    $cantidades[(int) $l['id']] = (float) $l['cantidad'];
                }
            }
            $r = $this->traslados->recibir($n, $id, $cantidades, (int) $request->user()->getKey());

            return response()->json(['traslado' => $this->traslados->ver($n, $id), 'repetido' => $r['repetido'],
                'message' => $r['repetido'] ? 'Ese traslado ya estaba recibido.' : 'Recibido: ya está en tus existencias.']);
        });
    }

    public function cancelar(Request $request, int $id): JsonResponse
    {
        return $this->responder(function () use ($request, $id) {
            $n = $this->negocio($request);
            $r = $this->traslados->cancelar($n, $id, (int) $request->user()->getKey());

            return response()->json(['traslado' => $this->traslados->ver($n, $id), 'repetido' => $r['repetido'],
                'message' => 'Traslado cancelado: la mercancía volvió a la tienda de origen.']);
        });
    }

    private function negocio(Request $request): int
    {
        return (int) $request->attributes->get('busines_id');
    }
}
