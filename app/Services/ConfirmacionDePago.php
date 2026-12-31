<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\OrderStatusUpdated;
use App\Events\PaymentStatusUpdated;
use App\Models\Order\OrdersSales;
use App\Models\Order\OrdersSalesDetail;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use App\Models\Payment\PaymentTransaction;
use App\Services\Comercial\Captacion;
use App\Services\Inventario\InventarioV3;
use App\Support\ComisionDeBold;
use App\Support\Moneda;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// ADR-006 §2: lo que Bold contesta al consultarlo, nunca lo que diga un aviso, decide el cobro.
class ConfirmacionDePago
{
    public const COBRADO = 'cobrado';

    public const RECHAZADO = 'rechazado';

    public const EN_CURSO = 'en_curso';

    // El cobro llegó tarde a un pago ya cancelado o con otro monto: la plata se devuelve a mano.
    public const SIN_COBRO = 'sin_cobro';

    // Lo que lee el panel de pagos para sacar el cobro que hay que devolver a mano.
    public const MARCA_SIN_CAPTURAR = 'Cobro que no se pudo capturar: devolver a mano.';

    // Estados finales de Bold en que el cobro no se logró.
    public const FALLIDOS = ['REJECTED', 'FAILED', 'VOIDED', 'EXPIRED'];

    public function __construct(
        private readonly InventarioV3 $inventario,
        private readonly ProgramaDeReferidos $referidos,
    ) {}

    /** @param array<string, mixed> $consulta lo que respondió `BoldService::checkPayment` */
    public function aplicar(PaymentIntent $intento, array $consulta, bool $avisarRechazo = true): string
    {
        $estado = strtoupper((string) ($consulta['status'] ?? ''));
        $nuevo = false;
        $cortado = false;

        $resultado = DB::transaction(function () use ($intento, $consulta, $estado, &$nuevo, &$cortado) {
            $pago = Payment::where('payment_intent_id', $intento->id)->lockForUpdate()->first();
            $transaccion = PaymentTransaction::where('payment_intent_id', $intento->id)->orderByDesc('id')->lockForUpdate()->first();

            if ($pago === null || $transaccion === null) {
                return self::SIN_COBRO;
            }

            if ($pago->status === 'succeeded') {
                return self::COBRADO;
            }

            if ($pago->status !== 'pending') {
                return $estado === 'APPROVED' ? $this->cobroTardio($pago, $consulta) : self::RECHAZADO;
            }

            if ($estado === 'APPROVED') {
                return $this->cobrar($intento, $pago, $transaccion, $consulta, $nuevo);
            }

            if (in_array($estado, self::FALLIDOS, true)) {
                // Sin respuesta guardada, el cobro se cortó y al comprador se le prometió el resultado.
                $cortado = $transaccion->response === null;
                $this->rechazar($intento, $pago, $transaccion, $consulta);

                return self::RECHAZADO;
            }

            // Sigue en curso (PROCESSING, o PENDING en PSE): solo se guarda lo último que dijo.
            $transaccion->forceFill(['response' => $this->conLoDeAntes($transaccion, $consulta)])->save();

            return self::EN_CURSO;
        });

        if ($resultado === self::COBRADO || $resultado === self::RECHAZADO) {
            $this->anunciar($intento, $nuevo, $avisarRechazo && $cortado);
        }

        return $resultado;
    }

    /** @param array<string, mixed> $consulta */
    private function cobrar(PaymentIntent $intento, Payment $pago, PaymentTransaction $transaccion, array $consulta, bool &$nuevo): string
    {
        $monto = $consulta['amount']['total_amount'] ?? ($consulta['amount']['total'] ?? null);
        $moneda = $consulta['amount']['currency'] ?? null;

        // Sin monto no hay cómo saber qué se cobró: se deja para revisar a mano en vez de capturar.
        if (! is_numeric($monto) || round((float) $monto, 2) !== round((float) $pago->amount, 2)) {
            return $this->cobroTardio($pago, $consulta, 'el monto de Bold no es el del pedido');
        }

        if ($moneda !== null && Moneda::codigo((string) $moneda) !== Moneda::codigo((string) $pago->currency)) {
            return $this->cobroTardio($pago, $consulta, 'la moneda de Bold no es la del pedido');
        }

        $idBold = (string) ($consulta['transaction_id'] ?? $transaccion->provider_transaction_id ?? '');
        $transaccion->forceFill([
            'status' => 'succeeded',
            'provider_transaction_id' => $idBold !== '' ? $idBold : null,
            'response' => $this->conLoDeAntes($transaccion, $consulta),
        ])->save();
        $intento->forceFill(['status' => 'succeeded'])->save();

        $venta = OrdersSales::whereKey($pago->sale_id)->lockForUpdate()->firstOrFail();

        if ($venta->channel === 'pos') {
            return $this->cobrarEnMostrador($venta, $pago, $transaccion, $idBold);
        }

        $pago->forceFill([
            'status' => 'succeeded',
            'paid_at' => now(),
            'payment_transaction_id' => $transaccion->id,
            'provider_payment_id' => $idBold !== '' ? $idBold : null,
            // Se congela al cobrar: después el pago ya no se puede tocar y cambiar la tarifa no lo reescribe.
            'gateway_fee' => ComisionDeBold::estimar((int) $pago->payment_method_id, (float) $pago->amount),
        ])->save();

        // El pedido escondido mientras esperaba el pago pasa a existir para la tienda.
        if ($venta->status === 'draft') {
            $venta->forceFill(['status' => 'pending'])->save();
            $nuevo = true;
            app(PreordenDelChat::class)->refrescarPorVenta((int) $venta->id);
        }

        return self::COBRADO;
    }

    // El QR del mostrador: la venta se confirma, descuenta el kardex, cobra y se cierra a la vez.
    private function cobrarEnMostrador(OrdersSales $venta, Payment $pago, PaymentTransaction $transaccion, string $idBold): string
    {
        $venta->forceFill(['status' => 'confirmed', 'confirmed_at' => now()])->save();

        foreach (OrdersSalesDetail::where('sale_id', $venta->id)->pluck('id') as $lineaId) {
            $this->inventario->venderEnMostrador((int) $lineaId, $venta->created_by);
        }

        $pago->forceFill([
            'status' => 'succeeded',
            'paid_at' => now(),
            'payment_transaction_id' => $transaccion->id,
            'provider_payment_id' => $idBold !== '' ? $idBold : null,
            'gateway_fee' => ComisionDeBold::estimar((int) $pago->payment_method_id, (float) $pago->amount),
        ])->save();
        $venta->forceFill(['status' => 'completed', 'completed_at' => now()])->save();

        // Primera compra completada: si el comprador fue referido, su padrino cobra la meta (P14).
        $this->referidos->calificarPorVenta($venta);
        app(Captacion::class)->marcarPrimeraCompra($venta);

        return self::COBRADO;
    }

    /** @param array<string, mixed> $consulta */
    private function rechazar(PaymentIntent $intento, Payment $pago, PaymentTransaction $transaccion, array $consulta): void
    {
        $transaccion->forceFill(['status' => 'failed', 'response' => $this->conLoDeAntes($transaccion, $consulta)])->save();
        $intento->forceFill(['status' => 'failed'])->save();
        $pago->forceFill(['status' => 'failed'])->save();

        $venta = OrdersSales::whereKey($pago->sale_id)->lockForUpdate()->firstOrFail();

        // El pedido sin pagar sigue escondido, pero suelta lo apartado; la venta del mostrador no ocurrió.
        if ($venta->status === 'draft') {
            DB::table('inventory_reservations')->where('sale_id', $venta->id)->where('status', 'active')
                ->update(['status' => 'released']);
            app(PreordenDelChat::class)->refrescarPorVenta((int) $venta->id, true);
        } elseif ($venta->channel === 'pos' && $venta->status === 'pending') {
            // El datáfono del mostrador se reenvía: la venta sigue abierta hasta que la tienda la cancele.
            if (! CobroDeMostradorConDatafono::esDeMostrador((string) $intento->provider_reference)) {
                $venta->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancellation_reason' => 'No se pagó con QR'])->save();
            }
        } elseif (str_starts_with((string) $intento->provider_reference, CobroEnLaPuertaConQr::PREFIJO)) {
            // El QR de la puerta rechazado o vencido: el pedido vuelve a efectivo por cobrar, sin esperar al domiciliario.
            CobroEnLaPuertaConQr::efectivoPendiente($venta);
        } elseif (str_starts_with((string) $intento->provider_reference, CobroConDatafono::PREFIJO)) {
            CobroConDatafono::reponerTrasRechazo($venta, $intento);
        }
    }

    /** @param array<string, mixed> $consulta */
    private function cobroTardio(Payment $pago, array $consulta, string $porque = 'el pago ya no esperaba cobro'): string
    {
        Log::error('Bold cobró un pago que no se puede capturar: hay que devolverlo a mano', [
            'payment_id' => $pago->id,
            'sale_id' => $pago->sale_id,
            'transaction_id' => $consulta['transaction_id'] ?? null,
            'motivo' => $porque,
        ]);

        self::marcarSinCapturar((int) $pago->payment_intent_id, $consulta, $porque);

        return self::SIN_COBRO;
    }

    // El barrido, el sondeo y el cuadre no pasan por el aviso: la marca queda en la base.
    /** @param array<string, mixed> $consulta */
    public static function marcarSinCapturar(int $intentoId, array $consulta, string $porque): void
    {
        DB::table('payment_events')->insertOrIgnore([
            'provider' => PagoEnLinea::PROVEEDOR,
            'notification_id' => 'sin-captura:'.$intentoId,
            'event_type' => 'UNMATCHED_CAPTURE',
            'reference_id' => (string) PaymentIntent::whereKey($intentoId)->value('provider_reference'),
            'payload' => json_encode($consulta),
            'received_at' => now(),
            'processed_at' => now(),
            'processing_error' => self::MARCA_SIN_CAPTURAR.' ('.$porque.')',
            'payment_intent_id' => $intentoId,
        ]);
    }

    // La respuesta del alta trae el QR y el enlace: una consulta posterior no los borra.
    /**
     * @param  array<string, mixed>  $consulta
     * @return array<string, mixed>
     */
    private function conLoDeAntes(PaymentTransaction $transaccion, array $consulta): array
    {
        $antes = $transaccion->response ?? [];

        return array_merge($antes, $consulta, ['next_actions' => array_merge(
            is_array($antes['next_actions'] ?? null) ? $antes['next_actions'] : [],
            array_filter(is_array($consulta['next_actions'] ?? null) ? $consulta['next_actions'] : []),
        )]);
    }

    // Después del commit y tolerando fallos: el cobro ya quedó guardado; perder el aviso solo demora.
    private function anunciar(PaymentIntent $intento, bool $nuevo, bool $rechazoCortado = false): void
    {
        $pago = Payment::where('payment_intent_id', $intento->id)->first();
        $venta = OrdersSales::find($intento->sale_id);

        try {
            if ($nuevo && $venta !== null) {
                AvisoDePedidoNuevo::anunciar($venta);
                AvisoDelCobro::confirmado($venta);
            }

            if ($rechazoCortado && $venta !== null) {
                AvisoDelCobro::rechazado($venta);
            }

            if ($pago !== null) {
                PaymentStatusUpdated::dispatch($pago);
            }

            // El pedido que ya estaba en el tablero cambió de forma de pago: se avisa a la tienda.
            if (! $nuevo && $venta !== null && $venta->channel !== 'pos' && ! $venta->esperandoPago()) {
                OrderStatusUpdated::dispatch($venta);
            }
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar el cambio del pago', ['intent_id' => $intento->id, 'error' => $e->getMessage()]);
        }
    }
}
