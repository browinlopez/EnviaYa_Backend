<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Events\PaymentStatusUpdated;
use App\Http\Controllers\Controller;
use App\Models\Negocio\VentaDeMostrador;
use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentEvent;
use App\Models\Payment\PaymentIntent;
use App\Services\AvisoDelCobro;
use App\Services\CobroDeMostradorConQr;
use App\Services\ConfirmacionDePago;
use App\Services\LiberacionDelCobroFallido;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class BoldWebhookController extends Controller
{
    /**
     * Tipos de evento de Bold que aprueban o rechazan la venta.
     * https://developers.bold.co/webhook
     */
    private const APPROVED_TYPES = ['SALE_APPROVED'];

    /*
     * `VOID_REJECTED` NO VA ACÁ, Y ESTABA.
     *
     * Son dos cosas opuestas que se leen parecido:
     *
     *   VOID_APPROVED → la anulación se hizo. La venta se deshizo.
     *                   El pedido pierde el pago. Correcto.
     *   VOID_REJECTED → la anulación FALLÓ. O sea que la venta
     *                   SIGUE APROBADA y la plata sigue cobrada.
     *
     * Con el segundo acá dentro pasaba esto: se intentaba anular un cobro,
     * Bold respondía que no se pudo, y el sistema le quitaba el pago a un
     * pedido que estaba pagado de verdad. El cliente con la plata debitada y
     * el pedido marcado como rechazado.
     *
     * Ahora cae en la rama informativa de `applyStatus`: se guarda el evento
     * —queda el rastro de que la anulación se intentó y no salió— y el estado
     * del pedido no se toca, que es justo lo que corresponde.
     *
     * Los cuatro tipos que existen están en https://developers.bold.co/webhook
     */
    private const REJECTED_TYPES = ['SALE_REJECTED', 'VOID_APPROVED'];

    public function handle(Request $request)
    {
        $rawBody = $request->getContent();

        if (! $this->hasValidSignature($request, $rawBody)) {
            Log::warning('Bold webhook: firma inválida', [
                'ip' => $request->ip(),
            ]);

            return response()->json(['message' => 'Firma inválida'], 400);
        }

        $payload = json_decode($rawBody, true);

        if (! is_array($payload)) {
            return response()->json(['message' => 'Payload inválido'], 400);
        }

        $notificationId = $payload['id'] ?? null;
        $type = $payload['type'] ?? null;
        $transactionId = $payload['subject'] ?? ($payload['data']['payment_id'] ?? null);
        $reference = $payload['data']['metadata']['reference'] ?? null;

        /*
         * IDEMPOTENCIA: Bold reenvía la misma notificación cuando una entrega
         * tarda, y esta ruta es la que marca pedidos como pagados.
         *
         * ANTES SE PREGUNTABA `where('payload->id', $id)->exists()`, y eso
         * tenía dos problemas. Medido con `EXPLAIN`: `type=ALL`,
         * `key=NINGUNA` — un escaneo completo de `payment_events` en cada
         * aviso, sobre una tabla que crece con cada cobro para siempre. No hay
         * índice posible sobre una ruta dentro de un JSON. Y era
         * comprobar-luego-insertar: dos entregas simultáneas de la misma
         * notificación pasan las dos la comprobación antes de que ninguna haya
         * insertado.
         *
         * Ahora la llave vive en su columna, con índice ÚNICO. La búsqueda es
         * por índice, y el duplicado lo decide la BASE: si dos entregas llegan
         * a la vez, una inserta y la otra choca. Eso no se puede perder en un
         * refactor.
         *
         * SIN `id` TAMBIÉN SE DESCARTA, que antes no: el guardia era
         * `if ($notificationId && ...)`, así que un aviso sin llave se
         * procesaba cada vez que llegara. La llave de reserva es el hash del
         * cuerpo crudo — dos avisos sin `id` y con el cuerpo idéntico son el
         * mismo aviso, porque no hay nada más que los distinga.
         *
         * QUÉ SALVA ESTO HOY, dicho para no exagerar: un duplicado que pasara
         * tampoco cobraba dos veces, porque `ConfirmacionDePago::confirmar()`
         * es idempotente a propósito. O sea que esto es defensa en profundidad,
         * no la reparación de una avería en curso: lo que se gana es que la
         * corrección deje de depender de un `if` en otro archivo.
         */
        $llave = $notificationId ?: 'sha256:'.hash('sha256', $rawBody);

        if (PaymentEvent::where('notification_id', $llave)->exists()) {
            return response()->json(['ok' => true, 'duplicated' => true]);
        }

        try {
            PaymentEvent::create([
                'provider' => 'bold',
                'notification_id' => $llave,
                'event_type' => $type ?? 'unknown',
                'reference_id' => $reference ?? $transactionId ?? 'unknown',
                'payload' => $payload,
                'received_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            /*
             * La otra entrega ganó la carrera entre la comprobación y el
             * insert. No es un error: es exactamente lo que el índice único
             * viene a resolver, y la respuesta es la misma que para cualquier
             * duplicado.
             */
            Log::info('Bold webhook: aviso duplicado atrapado por el indice', [
                'notification_id' => $llave,
            ]);

            return response()->json(['ok' => true, 'duplicated' => true]);
        }

        /*
         * UNA VENTA DEL MOSTRADOR no es un pedido: no tiene `Payment` ni
         * `PaymentIntent`. Su referencia empieza por `MOS-` y se resuelve
         * aparte. Ver `CobroDeMostradorConQr`.
         */
        if (CobroDeMostradorConQr::esDeMostrador($reference)) {
            $venta = VentaDeMostrador::where('bold_referencia', $reference)->first();
            if ($venta) {
                $cobro = app(CobroDeMostradorConQr::class);
                if (in_array($type, self::APPROVED_TYPES, true)) {
                    $cobro->confirmar($venta);
                } elseif (in_array($type, self::REJECTED_TYPES, true)) {
                    $cobro->rechazar($venta);
                }
            }

            return response()->json(['ok' => true, 'matched' => (bool) $venta]);
        }

        $payment = $this->resolvePayment($transactionId, $reference);

        if (! $payment) {
            Log::warning('Bold webhook: no se encontró el pago', [
                'transaction_id' => $transactionId,
                'reference' => $reference,
            ]);

            // Ya quedó registrado en payment_events; respondemos 200 para que
            // Bold no reintente algo que de todas formas no vamos a poder casar.
            return response()->json(['ok' => true, 'matched' => false]);
        }

        $this->applyStatus($payment, $type, $payload);

        return response()->json(['ok' => true]);
    }

    private function hasValidSignature(Request $request, string $rawBody): bool
    {
        $signature = $request->header('x-bold-signature');

        if (! $signature) {
            return false;
        }

        $secret = (string) config('services.bold.webhook_secret', '');
        $modoPruebas = (bool) config('services.bold.modo_pruebas', false)
            && config('services.bold.entorno') !== 'produccion';

        // Un HMAC con llave vacía lo calcula cualquiera: sin llave solo pasa el sandbox declarado.
        if ($secret === '' && ! $modoPruebas) {
            Log::error('Bold webhook: falta la llave secreta de Bold y no hay modo pruebas; se rechaza');

            return false;
        }

        $encoded = base64_encode($rawBody);
        $llaves = [$secret];

        if ($modoPruebas) {
            // Bold sandbox firma con llave vacía; que quede a la vista si esto llega a un servidor real.
            Log::warning('Bold webhook: BOLD_MODO_PRUEBAS activo, se admite la firma con llave vacía');
            $llaves = array_unique(['', $secret]);
        }

        foreach ($llaves as $llave) {
            if (hash_equals(hash_hmac('sha256', $encoded, $llave), $signature)) {
                return true;
            }
        }

        return false;
    }

    private function resolvePayment(?string $transactionId, ?string $reference): ?Payment
    {
        if ($transactionId) {
            $payment = Payment::where('provider', 'bold')
                ->where('provider_payment_id', $transactionId)
                ->first();

            if ($payment) {
                return $payment;
            }
        }

        if ($reference) {
            $intent = PaymentIntent::where('bold_reference_id', $reference)->first();

            if ($intent) {
                // Sin transacción conocida, el aviso es del cobro que se cortó antes de saberla.
                return Payment::where('orderSales_id', $intent->orderSales_id)
                    ->where('provider', 'bold')
                    ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [Payment::SIN_RESPUESTA])
                    ->orderBy('payments_id')
                    ->first();
            }
        }

        return null;
    }

    private function applyStatus(Payment $payment, ?string $type, array $payload): void
    {
        $isApproved = in_array($type, self::APPROVED_TYPES, true);
        $isRejected = in_array($type, self::REJECTED_TYPES, true);

        if (! $isApproved && ! $isRejected) {
            // Evento informativo que no cambia el resultado final del pago.
            $payment->update(['provider_snapshot' => $payload]);

            return;
        }

        // Solo la anulación que pedimos al devolver deshace un cobro ya aprobado.
        $anulacionPedida = $type === 'VOID_APPROVED' && $payment->refund_status === 'anulada';

        if ($isRejected && (int) $payment->payment_status === 1 && ! $anulacionPedida) {
            Log::warning(LiberacionDelCobroFallido::MARCA_REVISAR, [
                'payment_id' => $payment->getKey(), 'order_id' => $payment->orderSales_id, 'tipo' => $type,
            ]);

            return;
        }

        $cortado = $payment->status === Payment::SIN_RESPUESTA;

        $payment->update([
            'payment_status' => $isApproved ? 1 : 0,
            'status' => strtolower($type),
            'provider_snapshot' => $payload,
            'payment_date' => now(),
            // El pago guardado antes de un corte con Bold no conocía su transacción.
            'provider_payment_id' => $payment->provider_payment_id ?? ($payload['subject'] ?? null),
        ]);

        $order = OrdersSales::find($payment->orderSales_id);

        if ($order) {
            if ($isApproved) {
                /*
                 * Acá es donde el pedido nace cuando la persona ya cerró la app.
                 *
                 * Sin esto, un cobro que se resuelve tarde dejaba el pedido
                 * escondido para siempre: la tienda nunca se enteraba y el
                 * cliente había pagado.
                 */
                ConfirmacionDePago::confirmar($order);
            } elseif ($anulacionPedida) {
                $order->update(['payment_state' => OrdersSales::PAGO_RECHAZADO]);
            } else {
                app(LiberacionDelCobroFallido::class)->rechazar($order, (string) $type);

                if ($cortado && $order->refresh()->payment_state === OrdersSales::PAGO_RECHAZADO) {
                    AvisoDelCobro::rechazado($order);
                }
            }
        }

        /*
         * EL ANUNCIO VA APARTE Y TOLERA EL FALLO.
         *
         * Sin esto, con Reverb caido la llamada reventaba y Bold recibia un
         * 500 por un cobro que ya se habia aplicado: el pedido quedaba pagado
         * en la base y la pasarela lo daba por fallido, reintentando algo que
         * ya estaba hecho.
         *
         * Lo que no puede perderse es el PAGO, y eso ya esta guardado unas
         * lineas arriba. Perder el aviso en vivo solo cuesta que la pantalla
         * de la tienda tarde en enterarse, y la app recarga por su cuenta.
         *
         * Mismo criterio que `Avisos::para`, que ya lo hacia asi.
         */
        try {
            PaymentStatusUpdated::dispatch($payment->fresh());
        } catch (\Throwable $e) {
            Log::warning('Bold webhook: no se pudo anunciar el cambio de pago', [
                'payment_id' => $payment->getKey(),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
