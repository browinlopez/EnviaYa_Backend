<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Exceptions\FalloDeLaPasarela;
use App\Http\Controllers\Controller;
use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use App\Services\BoldService;
use App\Services\ConfirmacionDePago;
use App\Services\LiberacionDelCobroFallido;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PaymentController extends Controller
{
    /**
     * Estados de Bold en que el cobro ya terminó y NO se logró.
     *
     * Son finales: de aquí no se sale. Los documenta Bold en
     * https://www.developers.bold.co/pagos-en-linea/consulta-de-transacciones
     * junto con los que sí siguen en curso (`PROCESSING` y, en PSE, `PENDING`).
     */
    private const FALLIDOS = ['REJECTED', 'FAILED', 'VOIDED'];

    /**
     * Cuándo caduca el QR, según lo que mande Bold.
     *
     * `expires_at` viene en NANOSEGUNDOS, que no es una unidad que Carbon
     * entienda de entrada: pasárselo crudo da una fecha en el año cincuenta
     * mil. Se normaliza por tamaño en vez de confiar en la unidad, porque un
     * número mal escalado no falla al guardarlo —falla como una cuenta atrás
     * absurda en la pantalla del cliente—. Se admite también el `expires_in`
     * en segundos del formato viejo.
     *
     * Antes esto fijaba 10 minutos A MANO con solo VER el campo, sin leerlo.
     * Da lo mismo mientras Bold no cambie su valor por defecto —son 10
     * minutos—, pero es el reloj que le mostramos a quien está pagando: si el
     * comercio configura otra caducidad, el reloj miente.
     */
    private function caducidadDelQr(array $siguiente): ?Carbon
    {
        $crudo = $siguiente['expires_at'] ?? null;

        if (is_numeric($crudo)) {
            foreach ([1_000_000_000, 1_000_000, 1_000, 1] as $divisor) {
                $segundos = intdiv((int) $crudo, $divisor);

                // Una fecha creíble: entre 2020 y 2096. Fuera de ahí la
                // unidad no era esa.
                if ($segundos > 1_600_000_000 && $segundos < 4_000_000_000) {
                    /*
                     * LA ZONA VA EXPLÍCITA, Y SIN ELLA SE IBA 5 HORAS.
                     *
                     * `createFromTimestamp` nace en UTC. Eloquent guarda la
                     * hora de PARED sin zona, y al releerla la interpreta en
                     * la de la aplicación —Bogotá—: el mismo instante salía
                     * cinco horas más tarde. Un QR que caduca en diez minutos
                     * quedaba con cinco horas de vida en la pantalla.
                     *
                     * No pasaba con el camino viejo porque `now()` ya viene en
                     * la zona de la aplicación.
                     */
                    return Carbon::createFromTimestamp($segundos, config('app.timezone'));
                }
            }
        }

        $segundos = $siguiente['expires_in']
            ?? ($siguiente['qr']['expires_in'] ?? null);

        return $segundos ? now()->addSeconds((int) $segundos) : null;
    }

    /**
     * Crear intención de pago
     */
    public function createIntent(OrdersSales $order, BoldService $bold): PaymentIntent
    {
        $reference = 'ORD-'.$order->orderSales_id.'-'.Str::upper(Str::random(8));

        $body = [
            'reference_id' => $reference,
            'amount' => [
                'currency' => 'COP',
                'total_amount' => (int) $order->total,
            ],
            'description' => "Pago orden #{$order->orderSales_id}",

            /*
             * POR DÓNDE VUELVE LA PERSONA.
             *
             * Iba en null, y la documentación de Bold dice que es OBLIGATORIO
             * para PSE y para el botón de Bancolombia: son los que sacan al
             * cliente de la app y lo meten en la página del banco. Sin esta
             * URL, al aprobar el pago se queda ahí plantado, mirando una
             * pantalla de Bold sin forma de volver.
             *
             * Apunta a una página del sitio y no al esquema de la app
             * (`vecipaya://`) a propósito: Bold espera https, y los bancos
             * filtran lo que no lo sea. Esa página rebota al teléfono y, si no
             * puede, al menos le dice a la persona que su pago siguió su curso.
             */
            'callback_url' => rtrim((string) config('services.sitio.url'), '/')
                .'/pago/volver?ref='.$reference,

            'customer' => [
                'name' => $order->buyer->user->name ?? 'Cliente',
                'phone' => $order->buyer->user->phone ?? '3000000000',
                'email' => $order->buyer->user->email ?? 'test@test.com',

                /*
                 * `->name`, no la relación entera.
                 *
                 * `municipality` es un belongsTo y `department` un
                 * hasOneThrough: sin `->name` acá iba el MODELO COMPLETO
                 * serializado —id, department_id, created_at y todo—, y Bold
                 * responde `PI_001: customer: str type expected` y no crea la
                 * orden de pago.
                 *
                 * Estuvo así desde que se añadió este bloque y parecía
                 * funcionar porque las direcciones de prueba no tenían
                 * municipio: la relación resolvía a null, y null sí lo acepta.
                 * En cuanto una dirección está bien rellenada —que es el caso
                 * de cualquier cliente real— el pago falla.
                 *
                 * Se deja pasar el null cuando no hay municipio, que es lo que
                 * la pasarela ya venía admitiendo.
                 */
                /*
                 * `zip_code` y `country`, NO `postal_code` ni `country_code`.
                 *
                 * Con los nombres de antes Bold no se queja —la intención se
                 * crea igual, con 201— pero DESCARTA los dos campos en
                 * silencio. Comprobado el 2026-10-13 mandando este mismo
                 * cuerpo: la respuesta vuelve con
                 *
                 *     "billing_address": { "zip_code": null, "country": null }
                 *
                 * O sea que la dirección de facturación llegaba sin código
                 * postal y sin país. Eso no rompe el cobro, pero es
                 * exactamente lo que mira el motor de fraude, y en tarjeta es
                 * lo que decide si una compra pasa o se cae.
                 *
                 * Los nombres buenos son los que ya usaba el `payer` en
                 * PagoEnLinea.php —esos sí vuelven rellenos—; acá habían
                 * quedado los otros.
                 */
                'billing_address' => [
                    // Al recoger no hay dirección del pedido: se factura con la del negocio.
                    'street1' => $order->address->address ?? $order->business->address ?? 'Recoge en el negocio',
                    'street2' => '',
                    'city' => $order->address?->municipality?->name,
                    'zip_code' => '130001',
                    'province' => $order->address?->department?->name,
                    'country' => 'CO',
                    'phone' => $order->buyer->user->phone ?? '3000000000',
                ],
            ],
        ];

        $response = $bold->createIntent($body);

        return PaymentIntent::create([
            'orderSales_id' => $order->orderSales_id,
            'provider' => 'bold',
            'bold_reference_id' => $reference,
            'amount' => $order->total,
            'currency' => 'COP',
            'status' => $response['payload']['status'] ?? null,
            'response' => $response,
        ]);
    }

    /**
     * Crear pago (TARJETA / QR)
     */
    public function createPayment(
        OrdersSales $order,
        PaymentIntent $intent,
        array $payer,
        array $paymentMethod,
        array $products,
        Request $request,
        BoldService $bold
    ): Payment {

        $body = [
            'reference_id' => $intent->bold_reference_id,
            'payer' => $payer,
            'payment_method' => $paymentMethod,
            'amount' => [
                'currency' => 'COP',
                'total_amount' => (int) $order->total,
            ],
            /* "products" => $products, */
            'metadata' => [
                'key' => 'order_id',
                'value' => (string) $order->orderSales_id,
            ],
            'device_fingerprint' => [
                'device_type' => 'MOBILE',
                'os' => 'Android',
                'model' => 'ReactNative',
                'browser' => 'MobileApp',
                'java_enabled' => false,
                'language' => 'es',
                'color_depth' => 24,
                'screen_height' => 800,
                'screen_width' => 400,
                'time_zone_offset' => -300,
            ],
        ];

        // Se guarda antes de llamar a Bold: si la llamada se corta y Bold cobró, el pago ya existe.
        $pago = Payment::create([
            'orderSales_id' => $order->orderSales_id,
            'methods_id' => $order->methods_id,
            'provider' => 'bold',
            'amount' => $order->total,
            // Con el desglose real: sin `domicilio` el pago en línea no le daba ingreso al domiciliario.
            'subtotal' => $order->subtotal,
            'domicilio' => $order->domicilio,
            'domiciliary_fee' => $order->domiciliary_fee,
            'total' => $order->total,
            'status' => Payment::SIN_RESPUESTA,
            'payment_status' => 0,
            'provider_snapshot' => ['reference_id' => $intent->bold_reference_id],
            'payment_date' => now(),
            'state' => 1,
        ]);

        try {
            $boldResponse = $bold->makePayment($body);
        } catch (\Throwable $e) {
            // Un «no» de Bold no cobró nada; sin respuesta el pago queda pendiente para el barrido.
            if (! LiberacionDelCobroFallido::sinRespuesta($e)) {
                $pago->delete();
            }

            throw $e;
        }

        // Manejo del QR
        $next = $boldResponse['next_actions'] ?? [];

        $redirectUrl = $next['redirect_url'] ?? null;

        // Soporta ambos formatos (nuevo y viejo de Bold)
        $qrPayload = $next['qr_payload']
            ?? ($next['qr']['payload'] ?? null);

        $qrExpiresAt = $this->caducidadDelQr($next);

        // Guardamos el intento de pago como "running" / pending
        $pago->update([
            'provider_payment_id' => $boldResponse['transaction_id'] ?? null,
            'status' => 'running', // estado inicial
            'provider_snapshot' => $boldResponse,
            'redirect_url' => $redirectUrl,
            'qr_payload' => $qrPayload,
            'qr_expires_at' => $qrExpiresAt,
        ]);

        return $pago;
    }

    /**
     * Consultar estado del pago por query string (GET /payment/status).
     *
     * La app móvil (migrada a la API de dev97) manda el order_id numérico
     * como referenceId; internamente el estado se consulta con la referencia
     * Bold del intent más reciente de esa orden. Devuelve además `status` en
     * la raíz porque la app lo lee ahí.
     */
    public function checkStatusByReference(Request $request, BoldService $bold)
    {
        $reference = (string) $request->query('referenceId', '');

        if ($reference === '') {
            return response()->json(['message' => 'referenceId es requerido'], 422);
        }

        if (ctype_digit($reference)) {
            $intent = PaymentIntent::where('orderSales_id', $reference)
                ->orderByDesc('id')
                ->first();

            if (! $intent) {
                return response()->json(['message' => 'No hay intento de pago para esa orden'], 404);
            }

            $reference = $intent->bold_reference_id;
        }

        $payload = $this->checkStatus($reference, $bold)->getData(true);
        $payload['status'] = $payload['payment_status'] ?? null;

        return response()->json($payload);
    }

    /**
     * Consultar estado del pago
     */
    public function checkStatus(string $reference, BoldService $bold)
    {
        /*
         * UNA REFERENCIA QUE NO EXISTE NO ES UN FALLO DEL SERVIDOR.
         *
         * Esto no estaba envuelto, asi que la excepcion de `BoldService` subia
         * hasta arriba y salia un 500 con el cuerpo CRUDO de la pasarela
         * dentro de `message`:
         *
         *   {"payload":{"status_code":"PA_004","message":"Reference Error"},
         *    "errors":["Reference X not found"]}
         *
         * Dos cosas mal en una. Un 500 le dice al telefono «vuelve a
         * intentarlo» —y esta pantalla sondea cada pocos segundos, asi que
         * reintentaba una referencia que no va a aparecer nunca—. Y el cuerpo
         * de la pasarela, con su codigo interno y su texto en ingles, acababa
         * en la pantalla de alguien que compro arroz.
         *
         * Bold contesta un 404 limpio cuando la referencia no existe
         * —comprobado contra la pasarela, no supuesto— asi que se traduce a un
         * 404 nuestro con un texto propio. El resto sigue siendo 500, porque
         * un fallo de la pasarela SI es algo que hay que reintentar, pero con
         * un mensaje escrito para quien lo lee y el detalle en el registro.
         */
        try {
            $data = $bold->checkPayment($reference);
        } catch (FalloDeLaPasarela $e) {
            Log::warning('Bold no pudo informar del pago', [
                'referencia' => $reference,
                'estado_de_la_pasarela' => $e->estado(),
                'codigo' => $e->codigo(),
                // El cuerpo va AQUI y no en la respuesta.
                'respuesta' => $e->getMessage(),
            ]);

            if ($e->noExiste()) {
                return response()->json([
                    'message' => 'No encontramos ese pago.',
                ], 404);
            }

            return response()->json([
                'message' => 'No pudimos consultar el pago en este momento. '
                    .'Intenta de nuevo en un momento.',
            ], 500);
        }

        $status = strtoupper($data['status'] ?? '');

        $intent = PaymentIntent::where('bold_reference_id', $reference)->firstOrFail();
        $order = OrdersSales::findOrFail($intent->orderSales_id);

        // Buscamos el pago existente
        $payment = Payment::where('orderSales_id', $order->orderSales_id)
            ->where('provider_payment_id', $data['transaction_id'] ?? null)
            ->first();

        if ($payment) {
            // Solo actualizamos si estaba en 'running'
            if ($payment->status === 'running') {
                /*
                 * CONSULTAR EL ESTADO NO PUEDE BORRAR EL QR.
                 *
                 * Acá había dos fallos que se tapaban entre sí:
                 *
                 *  1. Leía `next_actions.qr.payload`, la forma VIEJA. Bold
                 *     manda `next_actions.qr_payload` —es la que usa el alta,
                 *     dos métodos más arriba—, así que esto salía null SIEMPRE.
                 *  2. Y ese null se guardaba encima del QR bueno.
                 *
                 * Resultado: el primer sondeo —a los 4 segundos— borraba el
                 * código que el cliente tenía delante. Si además la respuesta
                 * venía sin `next_actions`, se perdía la única forma de pagar
                 * que había.
                 *
                 * Ahora solo se pisa lo que de verdad llega: sin noticia del
                 * QR, se queda el que ya estaba.
                 */
                $siguiente = $data['next_actions'] ?? [];

                $redirectUrl = $siguiente['redirect_url'] ?? null;
                $qrPayload = $siguiente['qr_payload']
                    ?? ($siguiente['qr']['payload'] ?? null);

                $qrExpiresAt = $this->caducidadDelQr($siguiente);

                $cambios = [
                    'payment_status' => $status === 'APPROVED' ? 1 : 0,
                    'status' => strtolower($status),
                    'provider_snapshot' => $data,
                    'payment_date' => now(),
                ];

                if ($redirectUrl) {
                    $cambios['redirect_url'] = $redirectUrl;
                }
                if ($qrPayload) {
                    $cambios['qr_payload'] = $qrPayload;
                }
                if ($qrExpiresAt) {
                    $cambios['qr_expires_at'] = $qrExpiresAt;
                }

                $payment->update($cambios);

                /*
                 * EL SONDEO TIENE QUE CERRAR, IGUAL QUE EL WEBHOOK.
                 *
                 * Acá había dos cosas mal, y las dos se notan solo cuando el
                 * cobro se resuelve por este camino —que hoy es el ÚNICO que
                 * corre, porque webhook de Bold todavía no llega ninguno—.
                 *
                 *  1. Un pago rechazado dejaba el pedido en `pending_online`
                 *     PARA SIEMPRE. Bold da `REJECTED`, `FAILED` y `VOIDED`
                 *     como estados finales: de ahí no se mueve nadie. El
                 *     pedido quedaba escondido para la tienda, para el
                 *     comprador y para el domiciliario, esperando una
                 *     confirmación que ya se sabía que no iba a venir.
                 *
                 *  2. Al aprobar escribía `payment_state = 'paid'` a mano y
                 *     se SALTABA `ConfirmacionDePago`. El pedido aparecía en
                 *     las listas —`scopeConfirmados` lo deja pasar— pero sin
                 *     el anuncio: ni websocket a la pantalla abierta, ni push
                 *     al que cerró la app. La tienda tenía el pedido pagado
                 *     delante y nada le avisaba. Justo lo que el servicio
                 *     existe para que no pase: los dos caminos tienen que
                 *     hacer exactamente lo mismo.
                 *
                 * Lo que no es final —`PROCESSING`, o el `PENDING` de PSE—
                 * sigue esperando, y por eso no se toca.
                 */
                if ($status === 'APPROVED') {
                    ConfirmacionDePago::confirmar($order);
                } elseif (in_array($status, self::FALLIDOS, true)) {
                    app(LiberacionDelCobroFallido::class)->rechazar($order, $status);
                }

                $order->refresh();
            }
        }

        return response()->json([
            'payment_status' => $status,
            'order_payment_state' => $order->payment_state,
            'data' => $data,
        ]);
    }
}
