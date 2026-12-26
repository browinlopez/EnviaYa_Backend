<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Exceptions\DatafonoPorEscoger;
use App\Exceptions\FalloDeLaPasarela;
use App\Http\Resources\Pagos\CobroConDatafonoResource;
use App\Models\Order\OrdersSales;
use App\Models\Payment\BoldTerminal;
use App\Models\Payment\Payment;
use App\Services\CobroConDatafono;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use RuntimeException;

// La tienda y el domiciliario cobran igual; solo cambia quién puede tocar el pedido.
trait RespondeElCobroConDatafono
{
    abstract protected function cobro(): CobroConDatafono;

    protected function enviarCobro(OrdersSales $venta, ?int $datafonoId): JsonResponse
    {
        try {
            $pago = $this->cobro()->cobrar($venta, $datafonoId);
        } catch (DatafonoPorEscoger $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => 'escoger_datafono',
                'datafonos' => $this->cobro()->datafonosPara($venta)->map(fn (BoldTerminal $d) => $d->forma())->values()], 422);
        } catch (FalloDeLaPasarela $e) {
            return response()->json(['message' => self::porQueBold($e->codigo()), 'reason' => 'bold'], 422);
        } catch (ConnectionException) {
            return response()->json(['message' => self::porQueBold(null), 'reason' => 'bold'], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $this->forma($venta, $pago)->response()->setStatusCode(201);
    }

    protected function verCobro(OrdersSales $venta): JsonResponse
    {
        return $this->forma($venta, $this->cobro()->consultar($venta))->response();
    }

    protected function cobrarEnEfectivo(OrdersSales $venta): JsonResponse
    {
        try {
            $pago = $this->cobro()->volverAEfectivo($venta);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json([
            'message' => 'El pedido se cobra en efectivo. Si el cliente ya pagó en el datáfono, el pago igual queda.',
            'payment_method_id' => (int) $pago->payment_method_id,
        ]);
    }

    private function forma(OrdersSales $venta, ?Payment $pago): CobroConDatafonoResource
    {
        return new CobroConDatafonoResource($venta, $pago, $this->cobro()->datafonosPara($venta));
    }

    // Lo que dice Bold, en palabras de quien está en la puerta (AP001 a AP006).
    private static function porQueBold(?string $codigo): string
    {
        return match ($codigo) {
            'AP004' => 'Ese datáfono no está conectado. En la app Bold: Mi perfil, Preferencias de cobro, Conexiones API.',
            'AP003' => 'Bold no tiene activo ese medio de pago en el datáfono.',
            default => 'No se pudo enviar el cobro al datáfono. Cobra en efectivo o intenta de nuevo.',
        };
    }
}
