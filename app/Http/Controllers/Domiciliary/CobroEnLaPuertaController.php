<?php

declare(strict_types=1);

namespace App\Http\Controllers\Domiciliary;

use App\Exceptions\FalloDeLaPasarela;
use App\Http\Controllers\Controller;
use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Services\CobroEnLaPuertaConQr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

// En la puerta: el efectivo se cambia por un QR, se sigue el cobro o se vuelve a efectivo.
class CobroEnLaPuertaController extends Controller
{
    public function __construct(private readonly CobroEnLaPuertaConQr $cobro) {}

    public function generar(Request $request, int $id): JsonResponse
    {
        $venta = $this->suya($request, $id);

        try {
            return response()->json($this->forma($this->cobro->cobrar($venta)), 201);
        } catch (FalloDeLaPasarela) {
            return response()->json(['message' => 'No se pudo generar el QR. Cobra en efectivo o intenta de nuevo.'], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    public function estado(Request $request, int $id): JsonResponse
    {
        $pago = $this->cobro->consultar($this->suya($request, $id));

        return $pago === null
            ? response()->json(['message' => 'Este pedido no tiene un cobro con QR.'], 404)
            : response()->json($this->forma($pago));
    }

    public function efectivo(Request $request, int $id): JsonResponse
    {
        try {
            $pago = $this->cobro->volverAEfectivo($this->suya($request, $id));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => 'El pedido se cobra en efectivo.', 'payment_method_id' => (int) $pago->payment_method_id]);
    }

    private function suya(Request $request, int $id): OrdersSales
    {
        $venta = OrdersSales::findOrFail($id);
        abort_unless($this->cobro->esSuyo($venta, (int) $request->user()->user_id), 404);

        return $venta;
    }

    /** @return array<string, mixed> */
    private function forma(Payment $pago): array
    {
        return [
            'order_id' => (int) $pago->sale_id,
            'amount' => (float) $pago->amount,
            'status' => $pago->status,
            'paid' => $pago->status === 'succeeded',
            'qr_payload' => $pago->status === 'pending' ? $pago->qr_payload : null,
            'qr_expires_at' => $pago->qr_expires_at?->toIso8601String(),
        ];
    }
}
