<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Negocio\Concerns\RespuestasDeInventario;
use App\Http\Requests\Negocio\Inventario\CrearCompra;
use App\Http\Requests\Negocio\Inventario\DevolverCompra;
use App\Http\Requests\Negocio\Inventario\EditarCompra;
use App\Http\Requests\Negocio\Inventario\FiltroDeCompras;
use App\Http\Requests\Negocio\Inventario\GuardarProveedor;
use App\Http\Requests\Negocio\Inventario\RecibirCompra;
use App\Services\Inventario\ComprasDeLaTienda;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Proveedores y compras, siempre disponibles: son el registro interno de lo que entra a la tienda.
class ComprasDelNegocioController extends Controller
{
    use RespuestasDeInventario;

    public function __construct(private readonly ComprasDeLaTienda $compras) {}

    public function proveedores(Request $request): JsonResponse
    {
        return $this->enLaTienda($request, fn ($n) => response()->json(['proveedores' => $this->compras->proveedores($n)]));
    }

    public function crearProveedor(GuardarProveedor $request): JsonResponse
    {
        return $this->enLaTienda($request, fn ($n) => response()->json(
            ['id' => $this->compras->guardarProveedor($n, $request->validated()), 'message' => 'Proveedor guardado.'], 201));
    }

    public function editarProveedor(GuardarProveedor $request, int $id): JsonResponse
    {
        return $this->enLaTienda($request, fn ($n) => response()->json(
            ['id' => $this->compras->guardarProveedor($n, $request->validated(), $id), 'message' => 'Proveedor guardado.']));
    }

    public function retirarProveedor(Request $request, int $id): JsonResponse
    {
        return $this->enLaTienda($request, function ($n) use ($id) {
            $this->compras->retirarProveedor($n, $id);

            return response()->json(['message' => 'Proveedor retirado.']);
        });
    }

    public function index(FiltroDeCompras $request): JsonResponse
    {
        return $this->enLaTienda($request, fn ($n) => response()->json(['compras' => $this->compras->compras($n, $request->validated('status'))]));
    }

    public function ver(Request $request, int $id): JsonResponse
    {
        return $this->enLaTienda($request, fn ($n) => response()->json(['compra' => $this->compras->compra($n, $id)]));
    }

    public function crear(CrearCompra $request): JsonResponse
    {
        return $this->enLaTienda($request, function ($n) use ($request) {
            $d = $request->validated();
            $proveedor = isset($d['supplier_id']) ? (int) $d['supplier_id'] : null;
            if ((bool) ($d['recibida'] ?? false)) {
                $r = $this->compras->llegoMercancia($n, $proveedor, $d['lineas'], $d['notes'] ?? null, $request->user()?->getKey(),
                    $d['forma_de_pago'] ?? null, $d['referencia'], array_map('intval', $d['actualizar_costo'] ?? []));

                return response()->json(['compra' => $this->compras->compra($n, $r['id']), 'repetida' => $r['repetida'],
                    'message' => $r['repetida'] ? 'Esa mercancía ya estaba anotada.' : 'Listo: ya está en tus existencias.'], $r['repetida'] ? 200 : 201);
            }
            $id = $this->compras->crearCompra($n, $proveedor, $d['lineas'], $d['notes'] ?? null,
                (bool) ($d['borrador'] ?? false), $request->user()?->getKey(), $d['forma_de_pago'] ?? null);

            return response()->json(['compra' => $this->compras->compra($n, $id), 'message' => 'Compra guardada.'], 201);
        });
    }

    public function editar(EditarCompra $request, int $id): JsonResponse
    {
        return $this->enLaTienda($request, function ($n) use ($request, $id) {
            $this->compras->editarCompra($n, $id, $request->validated());

            return response()->json(['compra' => $this->compras->compra($n, $id), 'message' => 'Compra actualizada.']);
        });
    }

    public function confirmar(Request $request, int $id): JsonResponse
    {
        return $this->enLaTienda($request, function ($n) use ($id) {
            $this->compras->confirmar($n, $id);

            return response()->json(['compra' => $this->compras->compra($n, $id), 'message' => 'Compra confirmada.']);
        });
    }

    public function devolver(DevolverCompra $request, int $id): JsonResponse
    {
        return $this->enLaTienda($request, function ($n) use ($request, $id) {
            $d = $request->validated();
            $cantidades = [];
            foreach ($d['lineas'] as $l) {
                $cantidades[(int) $l['id']] = (float) $l['cantidad'];
            }
            $r = $this->compras->devolver($n, $id, $cantidades, $d['clave'], $d['nota'] ?? null, $request->user()?->getKey());

            return response()->json($r + ['compra' => $this->compras->compra($n, $id),
                'message' => $r['repetida'] ? 'Esa devolución ya estaba registrada.' : 'Devolución registrada: salió de tus existencias.']);
        });
    }

    public function cancelar(Request $request, int $id): JsonResponse
    {
        return $this->enLaTienda($request, function ($n) use ($id) {
            $this->compras->cancelar($n, $id);

            return response()->json(['message' => 'Compra cancelada.']);
        });
    }

    public function recibir(RecibirCompra $request, int $id): JsonResponse
    {
        return $this->enLaTienda($request, function ($n) use ($request, $id) {
            $d = $request->validated();
            $cantidades = [];
            foreach ($d['lineas'] as $l) {
                $cantidades[(int) $l['id']] = (float) $l['cantidad'];
            }
            $r = $this->compras->recibir($n, $id, $cantidades, $d['referencia'], array_map('intval', $d['actualizar_costo'] ?? []), $request->user()?->getKey());

            return response()->json($r + ['compra' => $this->compras->compra($n, $id),
                'message' => $r['repetida'] ? 'Esa entrega ya estaba recibida.' : 'Recibido: ya está en tus existencias.']);
        });
    }

    /** @param \Closure(int): JsonResponse $hacer */
    private function enLaTienda(Request $request, \Closure $hacer): JsonResponse
    {
        return $this->responder(fn () => $hacer((int) $request->attributes->get('busines_id')));
    }
}
