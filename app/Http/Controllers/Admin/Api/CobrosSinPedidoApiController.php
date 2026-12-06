<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DescartarCobroSinPedidoRequest;
use App\Http\Requests\Admin\ResolverCobroSinPedidoRequest;
use App\Models\Payment\Payment;
use App\Services\CobroSinPedido;
use DomainException;
use Illuminate\Http\JsonResponse;

// «Cobros sin pedido» del panel: la lista es `GET payments?status_group=sin_capturar`.
class CobrosSinPedidoApiController extends Controller
{
    public function __construct(private readonly CobroSinPedido $cobros) {}

    public function devolver(ResolverCobroSinPedidoRequest $request, int $id): JsonResponse
    {
        return $this->resolver($id, fn () => $this->cobros->devolver($id, (int) $request->user()->user_id, $request->validated('nota')),
            'Devolución enviada a Bold.');
    }

    public function asignar(ResolverCobroSinPedidoRequest $request, int $id): JsonResponse
    {
        $pedido = $request->validated('order_id');

        return $this->resolver($id, fn () => $this->cobros->asignar(
            $id, $pedido !== null ? (int) $pedido : null, (int) $request->user()->user_id, $request->validated('nota'),
        ), 'Cobro asignado: el pedido ya le llegó a la tienda.');
    }

    public function descartar(DescartarCobroSinPedidoRequest $request, int $id): JsonResponse
    {
        return $this->resolver($id, fn () => $this->cobros->descartar($id, (int) $request->user()->user_id, (string) $request->validated('nota')),
            'Cobro descartado con su nota.');
    }

    // 409 si ya se resolvió de otra forma o no es seguro asignar: el panel muestra el mensaje.
    private function resolver(int $id, \Closure $accion, string $mensaje): JsonResponse
    {
        abort_unless(Payment::whereKey($id)->exists(), 404, 'El pago no existe.');

        try {
            return response()->json(['message' => $mensaje] + $accion());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }
}
