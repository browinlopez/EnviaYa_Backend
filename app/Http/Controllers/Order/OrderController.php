<?php

declare(strict_types=1);

namespace App\Http\Controllers\Order;

use App\Events\OrderStatusUpdated;
use App\Exceptions\CuponQueNoAplica;
use App\Http\Controllers\Concerns\ComprobarPertenencia;
use App\Http\Controllers\Controller;
use App\Http\Requests\Order\MoverPedidoRequest;
use App\Http\Resources\Pedido\PedidoResource;
use App\Jobs\TrazarLaRutaDelPedido;
use App\Models\Business;
use App\Models\Buyer\Buyer;
use App\Models\Domiciliary;
use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use App\Models\User\UserAddress;
use App\Services\Ajustes;
use App\Services\ArmadoDelPedido;
use App\Services\AvisoDePedidoNuevo;
use App\Services\AvisoDePedidoParaTomar;
use App\Services\Avisos;
use App\Services\BoldService;
use App\Services\CancelacionDelPedido;
use App\Services\CobroContraEntrega;
use App\Services\CobrosVencidos;
use App\Services\CreditoDeTienda;
use App\Services\EconomiaDelPedido;
use App\Services\FacturaService;
use App\Services\LiberacionDelCobroFallido;
use App\Services\PagoEnLinea;
use App\Services\PinDeEntrega;
use App\Services\PlazoPorDistancia;
use App\Services\PreordenDelChat;
use App\Services\RecordatorioDeProgramados;
use App\Services\ReglasDeDespacho;
use App\Services\TarifaPorDistancia;
use App\Support\ErrorParaElCliente;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class OrderController extends Controller
{
    use ComprobarPertenencia;

    // Crear orden de venta
    public function store(
        Request $request,
        BoldService $bold,
        EconomiaDelPedido $economia,
        ArmadoDelPedido $armado,
        PagoEnLinea $pasarela,
        TarifaPorDistancia $distancias,
        LiberacionDelCobroFallido $liberacion,
        CobrosVencidos $cobros,
    ) {
        /* ========= COMPATIBILIDAD DE NOMBRES =========
           La app migrada a la API nueva manda business_id / payment_method_id
           / quantity; el contrato original usa busines_id / methods_id /
           amount. Se aceptan ambos. */
        if (! $request->filled('busines_id') && $request->filled('business_id')) {
            $request->merge(['busines_id' => $request->input('business_id')]);
        }
        if (! $request->filled('methods_id') && $request->filled('payment_method_id')) {
            $request->merge(['methods_id' => $request->input('payment_method_id')]);
        }
        $normalizedProducts = collect($request->input('products', []))
            ->map(fn ($p) => [
                'product_id' => $p['product_id'] ?? null,
                'amount' => $p['amount'] ?? $p['quantity'] ?? null,
                /*
                 * LO QUE HACE FALTA PARA VENDER AL PESO, y nada mas: esta
                 * normalizacion aplasta cada linea y lo que no se nombre aca
                 * se descarta en silencio. `amount` sigue viajando siempre
                 * --en una linea por peso vale 1-- para que la app ya
                 * publicada en las tiendas siga pidiendo igual.
                 */
                'pedido_por' => $p['pedido_por'] ?? null,
                'requested_qty' => $p['requested_qty'] ?? null,
                'requested_value' => $p['requested_value'] ?? null,
            ])->all();
        $request->merge(['products' => $normalizedProducts]);

        $request->validate([
            'user_id' => 'required|integer|exists:user,user_id',
            'busines_id' => 'required|integer|exists:business,busines_id',
            'address_id' => 'required_if:pickup,false|nullable|integer',
            'products' => 'required|array|min:1',
            // Pagar una preorden repitiendo una línea se llevaría el doble al precio pactado.
            'products.*.product_id' => 'required|integer'.($request->filled('preorder_message_id') ? '|distinct' : ''),
            'products.*.amount' => 'required|integer|min:1|max:1000',
            /*
             * El peso va en campos propios y `amount` se queda entero: migrar
             * esa regla a decimal cambiaria el significado de veintidos sitios
             * que la dan por hecha, en silencio.
             */
            'products.*.pedido_por' => 'sometimes|nullable|in:valor,cantidad',
            'products.*.requested_qty' => 'sometimes|nullable|numeric|min:0.001|max:5000',
            'products.*.requested_value' => 'sometimes|nullable|numeric|min:100|max:1000000',
            'methods_id' => 'required|integer|exists:payment_methods,methods_id',
            'payer' => 'nullable|array',
            'payment_method' => 'required_if:methods_id,2|array',
            'pickup' => 'sometimes|boolean',
            'pickup_time' => 'nullable|date',
            'is_scheduled' => 'sometimes|boolean',
            'delivery_date' => 'nullable|required_if:is_scheduled,true|date|after:now',
            // Opcional: el código que el usuario escribió en el carrito. El
            // descuento NO llega desde el cliente, se recalcula acá.
            'coupon_code' => 'sometimes|nullable|string|max:40',
            /*
             * El total que la app le PROMETIÓ al usuario. No se usa para
             * cobrar —el importe lo calcula el servidor— sino para detectar
             * que ya no coinciden y no cobrar algo que nadie aceptó. Opcional
             * por compatibilidad: las versiones que no lo manden se comportan
             * como antes.
             */
            'expected_total' => 'sometimes|nullable|numeric|min:0',
            /*
             * CON CUANTO VA A PAGAR, cuando paga en efectivo. Sirve para que
             * la tienda mande el cambio preparado.
             *
             * Es una ESTIMACION del cliente, no un compromiso: paga con lo que
             * lleve encima el dia de la entrega. Por eso NO se valida que
             * alcance para el total --un pedido no se puede bloquear porque
             * alguien escribio un numero bajo-- y por eso es opcional.
             */
            'cash_tendered' => 'sometimes|nullable|numeric|min:0|max:1000000',
            // La preorden del chat que se está pagando: exige que el negocio la haya confirmado.
            'preorder_message_id' => 'sometimes|nullable|integer',
        ]);

        /* ========= VALIDACIONES REALES ========= */

        // El `user_id` del cuerpo pedía a nombre de otro y con su dirección guardada.
        if ($no = $this->negarCuentaAjena($request, $request->user_id)) {
            return $no;
        }

        $buyer = Buyer::where('user_id', $request->user_id)->first();
        if (! $buyer) {
            return response()->json(['message' => 'Usuario comprador no encontrado'], 404);
        }

        $business = Business::find($request->busines_id);
        if (! $business) {
            return response()->json(['message' => 'Negocio no encontrado'], 404);
        }

        /*
         * Y que siga abierto.
         *
         * Filtrar los listados no basta: basta con conservar el identificador
         * —de un favorito guardado, de un pedido anterior, de una pantalla que
         * quedó abierta— para pedirle a una tienda que la operación creía
         * apagada. Acá es donde de verdad se cierra.
         */
        if (! $business->state) {
            return response()->json([
                'message' => 'Este negocio no está disponible.',
            ], 422);
        }

        /*
         * Y que no esté en pausa.
         *
         * Dos mensajes distintos para dos cosas distintas: arriba es una
         * tienda dada de baja —no vuelve hoy— y acá es el tendero que paró un
         * rato. Un «no disponible» para las dos manda al vecino a esperar algo
         * que no va a pasar, o a dejar de esperar algo que vuelve en una hora.
         *
         * Se comprueba ACÁ aunque los listados ya la escondan: basta con
         * conservar el identificador —un favorito, un pedido anterior, una
         * pantalla abierta desde antes de la pausa— para pedirle igual.
         */
        if (! $business->recibiendo_ahora) {
            return response()->json([
                'message' => 'El negocio dejó de recibir pedidos por ahora. Intenta más tarde o escoge otra.',
            ], 422);
        }

        $isPickup = (bool) ($request->pickup ?? false);

        // La dirección solo aplica (y solo se exige) para domicilio, y debe
        // pertenecer al usuario que ordena.
        $address = null;
        if (! $isPickup) {
            $address = UserAddress::find($request->address_id);
            if (! $address || (int) $address->user_id !== (int) $request->user_id) {
                return response()->json(['message' => 'Dirección no encontrada'], 404);
            }

            /*
             * Y QUE LA TIENDA REPARTA HASTA AHÍ.
             *
             * `operacion.radio_maximo_km` existía, los listados devolvían
             * `in_range` por negocio… y no lo miraba NADIE: ni la app ni esta
             * creación. Se podía pedir a 12,5 km a una tienda que reparte
             * hasta 6, con la tarifa del escalón correspondiente cobrada
             * tan campante.
             *
             * Va acá por lo mismo que el `state` de arriba: filtrar los
             * listados no basta, porque basta con conservar el identificador
             * —un favorito, un pedido anterior, una pantalla abierta— para
             * saltárselo. Esta es la puerta de verdad; lo que haga la app es
             * cortesía para no hacer perder el tiempo.
             *
             * Sin coordenadas se deja pasar: es la misma decisión que en la
             * tarifa, y bloquear una venta por un dato que la tienda todavía
             * no ha cargado sería castigarla por algo que no decidió.
             */
            $km = $distancias->kilometros(
                $business->latitude !== null ? (float) $business->latitude : null,
                $business->longitude !== null ? (float) $business->longitude : null,
                $address->latitude !== null ? (float) $address->latitude : null,
                $address->longitude !== null ? (float) $address->longitude : null,
            );

            if (! $distancias->reparteHasta($km)) {
                return response()->json([
                    'message' => 'Este negocio no reparte hasta tu dirección. Elige otra dirección o recoge en el negocio.',
                    'reason' => 'out_of_range',
                    'distance_km' => round($km, 2),
                    'max_km' => (float) Ajustes::valor('operacion.radio_maximo_km'),
                ], 422);
            }
        }

        /* ========= PRECIOS REALES DEL SERVIDOR =========
           La regla —el precio lo pone el servidor, no el carrito— vive entera
           en EconomiaDelPedido, junto al resto de lo que decide dinero. */
        [$prices, $missing, $surtido] = $economia->preciosDelServidor(
            $request->products,
            (int) $business->busines_id,
        );

        if ($missing->isNotEmpty()) {
            return response()->json([
                // El mensaje no distingue "no es de este negocio" de "ya no se
                // vende" a propósito: para quien pide son el mismo problema, y
                // la app tiene que reaccionar igual — quitarlo del carrito.
                'message' => 'Hay productos que ya no están disponibles en este negocio',
                'product_ids' => $missing->values(),
            ], 422);
        }

        /*
         * AL PESO, PERO SIN DECIR CUANTO.
         *
         * Le pasa a la app ya publicada en las tiendas, que no sabe que estos
         * campos existen. Se le dice que actualice nombrando los productos, en
         * vez de inventarles un peso y cobrarle al cliente algo que no pidio.
         */
        $sinPeso = $economia->lineasSinPeso($request->products, $surtido);

        if ($sinPeso !== []) {
            return response()->json([
                'message' => 'Actualiza la app para comprar productos que se venden al peso.',
                'product_ids' => $sinPeso,
            ], 422);
        }

        if ($fuera = $economia->lineasQueNoSePuedenPedirAsi($request->products, $surtido)) {
            return response()->json($fuera, 422);
        }

        /* ========= PROGRAMACIÓN ========= */
        $isScheduled = (bool) ($request->is_scheduled ?? false);
        $deliveryDate = null;

        if ($isScheduled) {
            $deliveryDate = Carbon::parse($request->delivery_date);
            $hour = (int) $deliveryDate->format('G');
            if ($hour < 7 || $hour > 20) {
                return response()->json([
                    'message' => 'Los pedidos programados solo se aceptan entre 7:00 AM y 9:00 PM',
                ], 422);
            }
        }

        if ($cortado = $this->cobroCortado($buyer, $business, (int) $request->methods_id, $cobros)) {
            return $cortado;
        }

        DB::beginTransaction();
        // Tras el commit no queda transacción propia: un rollBack ahí desharía la de quien nos llame.
        $abierta = true;
        $cobrando = false;

        try {
            $preorden = null;
            $aMano = [];
            if ($request->filled('preorder_message_id')) {
                $preorden = app(PreordenDelChat::class)->paraPagar(
                    (int) $request->input('preorder_message_id'),
                    (int) $request->user_id,
                    (int) $business->busines_id,
                    $request->products,
                );
                if (is_string($preorden)) {
                    DB::rollBack();

                    return PreordenDelChat::respuestaQueNoSePaga($preorden, (int) $request->input('preorder_message_id'));
                }
                $aMano = PreordenDelChat::preciosAMano($prices, $preorden[1]);
                $prices = PreordenDelChat::conPreciosPactados($prices, $preorden[1]);
            }

            /* ========= ORDEN ========= */

            /*
             * Las cifras que deciden dinero, todas de una vez.
             *
             * Vivian aca dentro, partidas en dos por la comprobacion del 409.
             * `EconomiaDelPedido` las calcula juntas porque juntas se
             * congelan: el subtotal a precio del servidor, el cupon, el
             * reparto del domicilio en tres, lo que gana el repartidor y la
             * comision de la plataforma.
             */
            $cifras = $economia->calcular(
                $request->products,
                $prices,
                $request->input('coupon_code'),
                (int) $request->user_id,
                (int) $business->busines_id,
                $isPickup,
                // Dónde está la tienda y dónde la puerta: de ahí sale la
                // tarifa por distancia. Sin coordenadas se cobra la base.
                $business->latitude !== null ? (float) $business->latitude : null,
                $business->longitude !== null ? (float) $business->longitude : null,
                $address?->latitude !== null ? (float) $address?->latitude : null,
                $address?->longitude !== null ? (float) $address?->longitude : null,
                $surtido,
                $aMano,
            );

            $subtotal = $cifras['subtotal'];
            $descuento = $cifras['descuento'];
            $domicilio = $cifras['domicilio'];
            $total = $cifras['total'];
            $cupon = $cifras['cupon'];
            $rebajaDomicilio = $cifras['rebajaDomicilio'];
            $domiciliaryFee = $cifras['domiciliaryFee'];
            $platformFee = $cifras['platformFee'];

            /*
             * ¿Sigue valiendo lo que la app prometió?
             *
             * El servidor siempre calculó bien —ignora los precios que manda el
             * cliente y usa los suyos— pero nadie comparaba, así que un cambio
             * de precio o de tarifa entre armar el carrito y tocar "Pagar" se
             * cobraba en silencio: la pantalla decía $18.400 y el pedido salía
             * por $21.900.
             *
             * Se responde 409 con el desglose real y NO se crea el pedido. Un
             * pedido por un importe que el usuario no aceptó es peor que un
             * pedido no creado: con el 409 la app puede enseñar la diferencia y
             * dejar que decida.
             *
             * El margen de un peso es por el redondeo de la app al pintar.
             */
            $esperado = $request->input('expected_total');

            if ($esperado !== null && abs((float) $esperado - $total) > 1) {
                DB::rollBack();

                return response()->json([
                    'message' => 'El precio cambió mientras armabas el pedido.',
                    'expected' => (float) $esperado,
                    'total' => $total,
                    'breakdown' => [
                        'subtotal' => $subtotal,
                        'delivery' => $domicilio,
                        'discount' => $descuento,
                    ],
                ], 409);
            }

            /*
             * El alta del pedido y su detalle. Dentro va la regla del
             * reintento: un segundo intento de pago reutiliza el pedido que
             * quedo a medias en vez de crear otro.
             */
            $order = $armado->guardar(
                $buyer,
                (int) $business->busines_id,
                $address?->address_id,
                (int) $request->methods_id,
                $request->products,
                $prices,
                $cifras,
                $isScheduled,
                $deliveryDate,
                $isPickup,
                $request->pickup_time,
                (int) $request->user_id,
                $request->filled('cash_tendered') ? (float) $request->input('cash_tendered') : null,
                $surtido,
            );

            /*
             * CRÉDITO DE LA TIENDA: se gasta acá, dentro de la misma
             * transacción. Si no alcanza —o la tienda no puede fiar hoy—
             * `consumir` lanza y el pedido se deshace entero: ni pedido, ni
             * existencias descontadas, ni cupón usado.
             */
            if ((int) $request->methods_id === CreditoDeTienda::METODO) {
                app(CreditoDeTienda::class)->consumir($order, (int) $request->user_id);
            }

            /* ========= PAGO ONLINE ========= */

            if ($preorden !== null) {
                app(PreordenDelChat::class)->marcarPagada($preorden[0], $preorden[1], (int) $order->orderSales_id);
            }

            $intent = null;

            // A Bold se le llama con el pedido ya guardado: un cobro nunca queda sin pedido al que apuntar.
            DB::commit();
            $abierta = false;

            if (in_array($request->methods_id, PagoEnLinea::CON_PASARELA)) {
                $cobrando = true;
                // Devuelve el intent porque su referencia viaja en la respuesta:
                // la app la necesita para consultar el estado del cobro.
                $cobro = $pasarela->cobrar(
                    $order, $request->products, $prices, $request, $bold,
                );
                $intent = $cobro?->intent;
                $payment = $cobro?->payment;

                /*
                 * SI EL COBRO NO SALE, EL PEDIDO NO EXISTE.
                 *
                 * Antes el pedido se guardaba igual y se le decía al cliente
                 * «tu pedido quedó registrado; elige efectivo o inténtalo de
                 * nuevo». Es lo peor de los dos mundos: la tienda ve entrar un
                 * pedido que nadie ha pagado y que quizá nadie pague, y el
                 * cliente se queda con un pedido a medias que no pidió así.
                 *
                 * Un cobro con pasarela sirve si pasa UNA de estas: deja una
                 * forma de pagar —el QR o el enlace—, ya quedó aprobado, o
                 * sigue en curso y lo confirmará el webhook. Esto último NO es
                 * un fallo y hay que dejarlo pasar: una tarjeta que Bold está
                 * procesando no tiene QR ni enlace que enseñar, y tumbar ahí el
                 * pedido sería rechazar cobros buenos.
                 *
                 * Lo que no vale es quedarse sin pago ninguno: ahí esto
                 * revienta, la transacción se deshace entera y no queda pedido.
                 */
                $enCurso = in_array(
                    strtolower((string) ($payment->status ?? '')),
                    ['processing', 'running', 'pending'],
                    true,
                );

                $hayComoPagar = $payment
                    && ($payment->qr_payload || $payment->redirect_url || $payment->payment_status || $enCurso);

                if (! $hayComoPagar) {
                    throw new \RuntimeException(
                        'No pudimos iniciar el cobro, así que no creamos el pedido. '
                        .'Inténtalo de nuevo o elige pago en efectivo.',
                    );
                }
                $cobrando = false;
            }

            /*
             * Avisar a la tienda de que le entró un pedido.
             *
             * Va DESPUÉS del commit a propósito: si se emitiera dentro de la
             * transacción, el tendero podría recibir el aviso de un pedido que
             * termina revirtiéndose y buscarlo en una lista donde no está.
             *
             * Y en un try, como los demás: si Reverb está caído, el pedido ya
             * está creado y cobrado. Perder el aviso significa que la tienda lo
             * verá al refrescar; hacer fallar la compra por no poder avisar
             * sería mucho peor.
             */
            try {
                /*
                 * Nada de avisar un pedido que aún no está pagado.
                 *
                 * El aviso hace sonar la tienda y le pinta el pedido en la
                 * pantalla al instante. Con un pago rechazado eso era llamar al
                 * tendero a preparar algo que nadie compró —y cada reintento
                 * volvía a llamarle—.
                 *
                 * Cuando el pago se confirme, `confirmarPagoDelPedido()` emite
                 * el aviso: llega unos segundos más tarde y ya es de verdad.
                 */
                if (! $order->esperandoPago()) {
                    AvisoDePedidoNuevo::anunciar($order);
                }
            } catch (\Throwable $e) {
                Log::warning('No se pudo anunciar el pedido nuevo', [
                    'order_id' => $order->orderSales_id,
                    'error' => $e->getMessage(),
                ]);
            }

            return response()->json([
                'message' => 'Orden creada',
                /*
                 * `loadMissing` y no `load`: `AvisoDePedidoNuevo::anunciar()`,
                 * unas lineas arriba, ya trajo `business` con sus duenios para
                 * mandar el push. Con `load` se volvia a pedir la misma fila
                 * —medido: `select * from business where busines_id in (1)` dos
                 * veces en la misma peticion—.
                 *
                 * No cambia la respuesta, y eso hubo que comprobarlo: con
                 * `loadMissing` el negocio llega con `owners` cargado, pero
                 * `toApi()` arma la clave `business` campo por campo
                 * —`business_id`, `name`, `address`, ...— asi que nada que se
                 * cargue de mas aparece en el JSON. En el otro `load` de este
                 * mismo controlador (`moverPedido`, al final) NO se puede
                 * hacer lo mismo: ahi el modelo se serializa entero y cualquier
                 * relacion cargada de mas SI saldria en la respuesta.
                 */
                'order' => new PedidoResource($order->loadMissing(PedidoResource::relaciones())),
                'bold_reference_id' => $intent->bold_reference_id ?? null,
                /*
                 * La app lee el QR / redirect de acá para el pago online.
                 *
                 * `status` va con ellos porque SIN ÉL la app no puede
                 * distinguir dos cosas opuestas: que la pasarela no diera
                 * forma de pagar, y que ya cobrara en el acto. Bold hace lo
                 * segundo con el QR cuando aprueba al instante: responde
                 * `approved` y SIN `next_actions`. La app lo leía como un
                 * fallo y le decía al cliente «no se pudo iniciar el pago,
                 * elige efectivo o inténtalo de nuevo» con el cobro ya hecho.
                 * Pagar dos veces el mismo pedido es el peor error posible.
                 */
                'action' => isset($payment) ? [
                    'qr_payload' => $payment->qr_payload ?? null,
                    'redirect_url' => $payment->redirect_url ?? null,
                    'status' => $payment->status ?? null,
                ] : null,
            ], 201);
        } catch (\RuntimeException $e) {
            if ($cobrando && LiberacionDelCobroFallido::sinRespuesta($e)) {
                return $this->cobroSinConfirmar($order, $e);
            }

            $this->deshacer($abierta, $cobrando, $liberacion, $order ?? null, $e);

            /*
             * Rechazos de cupón (vencido, agotado, tope por persona). El mensaje
             * ya viene redactado para quien pide y va tal cual: dejarlo caer en
             * el catch de abajo lo convertiría en "Error al crear la orden" y el
             * usuario reintentaría el mismo código sin saber qué pasó.
             */
            // Muchos cupones fallidos seguidos llegan como 429, igual que en la cotización.
            $estado = $e instanceof CuponQueNoAplica ? $e->estado : 422;

            return response()->json(['message' => $this->porQueNoSeCreo($e)], $estado);
        } catch (\Exception $e) {
            if ($cobrando && isset($order) && LiberacionDelCobroFallido::sinRespuesta($e)) {
                return $this->cobroSinConfirmar($order, $e);
            }

            $this->deshacer($abierta, $cobrando, $liberacion, $order ?? null, $e);

            /*
             * UN PEDIDO QUE NO SE CREA TIENE QUE DEJAR RASTRO.
             *
             * Esto devolvía «Error al crear la orden» y no escribía NADA en el
             * registro. Desde fuera es un 422 igual que una validación, así que
             * un fallo real —una tabla que falta, Bold caído, una columna
             * renombrada— se veía exactamente igual que «te falta la dirección»
             * y no quedaba en ningún sitio donde mirarlo después.
             *
             * Se descubrió probando el cobro por QR en el emulador: tres
             * intentos fallidos seguidos y cero líneas en el log. El `error` que
             * va en la respuesta solo lo ve quien esté mirando la pantalla en
             * ese momento, y en producción eso no es nadie.
             */
            Log::error('No se pudo crear el pedido', [
                'user_id' => $request->user()?->user_id,
                'busines_id' => $request->busines_id,
                'methods_id' => $request->methods_id,
                'excepcion' => $e->getMessage(),
                'en' => $e->getFile().':'.$e->getLine(),
            ]);

            return response()->json(['message' => $this->porQueNoSeCreo($e, reportar: false)], 422);
        } catch (\Throwable $e) {
            $this->deshacer($abierta, $cobrando, $liberacion, $order ?? null, $e);

            throw $e;
        }
    }

    // Sigue escondido esperando el cobro: si Bold cobró, el aviso o `pagos:vencer-cobros` lo confirman.
    private function cobroSinConfirmar(OrdersSales $order, \Throwable $e): JsonResponse
    {
        Log::warning('Bold no contestó al cobrar: el pedido queda esperando el pago', [
            'order_id' => $order->orderSales_id, 'error' => $e->getMessage(),
        ]);

        return response()->json([
            'message' => 'No pudimos confirmar el pago con el banco. Si te lo descontaron, tu pedido aparece solo '
                .'en unos minutos; si no, inténtalo de nuevo en un rato.',
            'reason' => 'cobro_sin_confirmar',
        ], 503);
    }

    // Un cobro cortado pudo salir: antes de cobrar otra vez se le pregunta a Bold por él.
    private function cobroCortado(Buyer $buyer, Business $business, int $metodo, CobrosVencidos $cobros): ?JsonResponse
    {
        $pedido = in_array($metodo, PagoEnLinea::CON_PASARELA, true)
            ? OrdersSales::where('buyer_id', $buyer->buyer_id)
                ->where('busines_id', $business->busines_id)
                ->where('payment_state', OrdersSales::ESPERANDO_PAGO)
                ->whereHas('payments', fn ($q) => $q->where('status', Payment::SIN_RESPUESTA))
                ->latest('orderSales_id')
                ->first()
            : null;

        if (! $pedido) {
            return null;
        }

        return match ($cobros->antesDeReintentar($pedido)) {
            CobrosVencidos::SIN_RESPUESTA => $this->cobroSinConfirmar(
                $pedido, new \RuntimeException('El cobro anterior sigue sin respuesta de Bold.'),
            ),
            CobrosVencidos::COBRADO => response()->json([
                'message' => 'Orden creada',
                'order' => new PedidoResource($pedido->refresh()->loadMissing(PedidoResource::relaciones())),
                'bold_reference_id' => PaymentIntent::where('orderSales_id', $pedido->orderSales_id)
                    ->latest('id')->value('bold_reference_id'),
                'action' => ['qr_payload' => null, 'redirect_url' => null, 'status' => 'approved'],
            ], 201),
            default => null,
        };
    }

    // Bold sin el medio se explica; lo demás puede traer SQL o el cuerpo crudo de la pasarela.
    private function porQueNoSeCreo(\Throwable $e, bool $reportar = true): string
    {
        if (str_contains($e->getMessage(), 'MCFG_004') || str_contains($e->getMessage(), 'Not Available')) {
            return 'Este método de pago no está disponible por el momento. Intenta con otro método.';
        }

        if (! $reportar) {
            return 'Error al crear la orden';
        }

        return ErrorParaElCliente::mensaje($e, 'Error al crear la orden');
    }

    // Antes del commit basta el rollBack; durante el cobro el pedido ya existe y hay que soltarlo.
    private function deshacer(
        bool $abierta,
        bool $cobrando,
        LiberacionDelCobroFallido $liberacion,
        ?OrdersSales $order,
        \Throwable $e,
    ): void {
        if ($abierta) {
            DB::rollBack();
        } elseif ($cobrando && $order !== null) {
            $liberacion->liberar($order, $e);
        }
    }

    /**
     * CANCELAR UN PEDIDO
     *
     * La app pintaba un botón "Cancelar" con estilo destructivo y SIN
     * `onPress`: el comprador creía que había cancelado y el pedido seguía su
     * curso. Del lado del servidor tampoco había por dónde: `updateStatus`
     * solo admite los estados 2, 3 y 4, así que el 5 —Cancelado, que existe en
     * el modelo— era inalcanzable.
     *
     * Va aparte de `updateStatus` a propósito, por dos motivos:
     *
     *  · Aquel no comprueba pertenencia de ninguna clase, y cancelar el pedido
     *    de otra persona con solo saber su identificador no es aceptable.
     *  · La regla de cuándo se puede cancelar es propia de esta acción y no
     *    tiene sentido mezclarla con las transiciones de la operación.
     *
     * SOLO MIENTRAS NADIE LO HAYA TOCADO. Estado 1 es "en preparación": la
     * tienda todavía no lo aceptó. En cuanto lo acepta hay comida preparándose
     * o un domiciliario en camino, y eso ya no lo deshace el cliente solo.
     *
     * ESTO ES SOLO LA PUERTA DEL COMPRADOR. Lo que hay que deshacer —el
     * inventario, el cupo de fiado, los usos de las promociones y del cupón,
     * la constancia y la devolución del dinero— vive en
     * `CancelacionDelPedido`. Vivía acá dentro, y por eso la tienda no tenía
     * cómo cancelar: el único camino al estado 5 exigía ser el comprador.
     */
    public function cancel(Request $request, $id, CancelacionDelPedido $cancelaciones)
    {
        $usuario = $request->user();

        // El pedido que espera o perdió el cobro en línea no existe para nadie: no se toca por número.
        $order = OrdersSales::with('buyer')->confirmados()->find($id);

        if (! $order) {
            return response()->json(['message' => 'Pedido no encontrado'], 404);
        }

        if (! $order->buyer || (int) $order->buyer->user_id !== (int) $usuario->user_id) {
            return response()->json(['message' => 'Este pedido no es tuyo.'], 403);
        }

        $tarde = fn () => response()->json([
            'message' => 'Ya no se puede cancelar: el negocio empezó a prepararlo. '
                .'Escríbele por el chat del pedido.',
        ], 422);

        if ((int) $order->state !== OrdersSales::NUEVO) {
            return $tarde();
        }

        /*
         * EL PORQUÉ, DICHO POR QUIEN CANCELA.
         *
         * Sin motivo, un pedido cancelado es un hueco: ni la tienda sabe si
         * fue culpa suya, ni se puede responder cuando el cliente pregunta tres
         * días después. No se exige —obligar a justificarse para cancelar es
         * una fricción fea— pero si viene, se guarda.
         */
        $hecho = $cancelaciones->cancelar(
            $order,
            (int) $usuario->user_id,
            CancelacionDelPedido::COMPRADOR,
            $request->input('motivo'),
            [OrdersSales::NUEVO],
        );

        if ($hecho['cambio']) {
            return $tarde();
        }

        if ($hecho['ya_estaba']) {
            return response()->json([
                'message' => 'Este pedido ya estaba cancelado.',
                'reason' => 'ya_cancelado',
            ], 409);
        }

        return response()->json([
            'message' => 'Pedido cancelado.'
                .($hecho['aviso'] ? ' '.$hecho['aviso'] : ''),
            'order' => new PedidoResource($order->fresh(PedidoResource::relaciones())),
            /* Para que la app pueda decirlo en pantalla y no solo en la
               campana: lo del dinero es lo primero que se pregunta. */
            'devolucion' => $hecho['devolucion'],
            'motivo' => $hecho['motivo'],
        ]);
    }

    /*
     * `esDuenoDelNegocio()` y `puedeMoverPedido()` SE MUDARON a
     * `App\Policies\OrdersSalesPolicy` el 14 de noviembre de 2026, sin
     * cambiar una coma de las reglas. §08 pide Policy por recurso; lo que
     * habia aqui eran metodos privados, o sea una regla de autorizacion que
     * solo podia usar quien la escribio.
     */

    // Actualizar estado de la orden (números)
    public function updateStatus(
        MoverPedidoRequest $request,
        CobroContraEntrega $cobros,
        ReglasDeDespacho $reglas,
        TarifaPorDistancia $distancias,
        PlazoPorDistancia $plazos,
    ) {

        /*
         * DOS PERSONAS TOCANDO EL MISMO PEDIDO A LA VEZ.
         *
         * Con veinte domiciliarios mirando la misma lista, dos tocan «aceptar»
         * en el mismo segundo el primer dia. Y por esta misma transicion pasa
         * tambien el tendero despachando, asi que la pareja puede ser un
         * domiciliario y la tienda.
         *
         * Leyendo con `find()` los dos veian estado 2, los dos pasaban la
         * comprobacion y los dos escribian: el ultimo ganaba y al otro se le
         * respondia «actualizado». Ese otro sale a repartir un pedido que no
         * lleva, y el cliente recibe dos motos.
         *
         * NO SE NOTA EN DESARROLLO: el servidor de PHP en Windows atiende una
         * peticion a la vez, asi que las dos van en fila y siempre sale bien.
         * En produccion, con php-fpm, van de verdad en paralelo.
         *
         * `lockForUpdate` hace que la segunda espere a que la primera termine
         * su transaccion y lea ya el estado nuevo, con lo que su comprobacion
         * de transicion falla como debe. Fuera de una transaccion el bloqueo se
         * suelta enseguida y no sirve de nada, de ahi el `DB::transaction`.
         */
        return DB::transaction(function () use ($request, $cobros, $reglas, $distancias, $plazos) {
            $order = OrdersSales::with('details', 'domiciliary')
                ->confirmados()
                ->lockForUpdate()
                ->find($request->order_id);

            return $this->moverPedido($request, $order, $cobros, $reglas, $distancias, $plazos);
        });
    }

    /**
     * El cambio de estado en si, ya con el pedido bloqueado.
     *
     * Va aparte para que el bloqueo de arriba envuelva TODO el camino —leer,
     * comprobar y escribir— sin tener que indentar trescientas lineas.
     */
    private function moverPedido(
        Request $request,
        ?OrdersSales $order,
        CobroContraEntrega $cobros,
        ReglasDeDespacho $reglas,
        TarifaPorDistancia $distancias,
        PlazoPorDistancia $plazos,
    ) {

        if (! $order) {
            return response()->json(['message' => 'Orden no encontrada'], 404);
        }

        // Quién es antes de qué hace: sin esto bastaba con saber el número del
        // pedido, que es correlativo.
        /*
         * LA REGLA VIVE EN `OrdersSalesPolicy::moverA`, no aqui. §08 pide
         * Policy por recurso y esto estaba en un metodo privado de este
         * controlador, asi que el segundo sitio que necesitara la misma regla
         * la habria escrito otra vez.
         *
         * `inspect()` y no `authorize()`: la Policy devuelve EL MOTIVO del
         * rechazo --tres mensajes distintos segun la transicion-- y la app los
         * ensena. `authorize()` lanzaria un 403 generico y se perderian.
         */
        $veredicto = Gate::inspect('moverA', [
            $order,
            (int) $request->state,
            $request->user_id,
        ]);

        if ($veredicto->denied()) {
            return response()->json(['message' => $veredicto->message()], 403);
        }

        // Acepta pedido
        $avisarParaTomar = false;

        if ($order->state == 1 && $request->state == 2) {
            $order->state = 2;
            /*
             * Ya hay algo que llevar: los domiciliarios del negocio se enteran.
             * Salvo que nadie lo vaya a llevar --lo recoge el cliente-- o que
             * sea para dentro de horas: ese lo anuncia el recordatorio de los
             * programados, media hora antes, y no ahora para que alguien lo
             * tome y se quede esperando toda la tarde.
             */
            $avisarParaTomar = ! $order->pickup
                && ! RecordatorioDeProgramados::faltaMucho($order);

            /*
             * Y se le dice al comprador, que hasta ahora no se enteraba.
             *
             * Este es el aviso que mas se espera de los cuatro: entre pedir y
             * que la tienda acepte es donde la gente duda de si el pedido
             * llego siquiera, y era justo el tramo en el que la app callaba.
             */
            Avisos::para(
                $order->buyer->user_id,
                'pedido_aceptado',
                "{$order->business->name} aceptó tu pedido y lo está preparando.",
                ['order_id' => $order->orderSales_id],
            );

            // Acepta domiciliario
        } elseif ($order->state == 2 && $request->state == 3) {
            /*
             * LO QUE SE VENDE AL PESO SE PESA ANTES DE SALIR.
             *
             * Si no, el domiciliario se lleva una bolsa cuyo contenido nadie
             * midio: el inventario queda descontado con lo que el cliente
             * pidio, que es una estimacion, y el tendero pierde la unica
             * oportunidad de registrar lo que de verdad entrego.
             *
             * Es una comprobacion sobre `weighing_state`, que es una
             * dimension aparte del estado del pedido: no hay un estado nuevo
             * que rompa el tablero del panel ni las apps publicadas.
             */
            if ((int) $order->weighing_state === OrdersSales::POR_PESAR) {
                return response()->json([
                    'message' => 'Este pedido lleva productos al peso: pesalos antes de despacharlo.',
                    'reason' => 'falta_pesaje',
                ], 422);
            }

            if (! $request->user_id) {
                return response()->json(['message' => 'Se requiere el user_id del domiciliario para esta transición.'], 422);
            }

            $domiciliary = Domiciliary::where('user_id', $request->user_id)->first();
            if (! $domiciliary) {
                return response()->json(['message' => 'Domiciliario no encontrado'], 404);
            }

            /*
             * Las reglas de asignacion viven en `ReglasDeDespacho`: por esta
             * transicion pasan el domiciliario aceptando y el tendero
             * despachando, y para los dos valen las mismas.
             */
            if ($impedimento = $reglas->impedimento($order, $domiciliary)) {
                return response()->json($impedimento, 422);
            }

            $order->state = 3;
            $order->domiciliary_id = $domiciliary->domiciliary_id;
            // Ancla del cronómetro de entrega en la app
            $order->dispatched_at = now();
            // Un PIN nuevo por viaje: ver `PinDeEntrega`.
            $order->pin_entrega = PinDeEntrega::generar();
            $order->pin_intentos = 0;
            $order->llego_at = null;

            /*
             * El plazo prometido se CONGELA acá, no se lee del ajuste cuando
             * alguien mira el informe. Si se leyera al consultar, subir el
             * estándar en el panel convertiría en "a tiempo" entregas pasadas
             * que llegaron tarde, y nadie podría saber contra qué se midió a
             * cada domiciliario. Mismo criterio que `domicilio` y
             * `domiciliary_fee`.
             */
            /*
             * Y depende de la DISTANCIA: prometerle veinte minutos a quien
             * vive a cinco kilómetros marcaba como "tarde" una entrega que
             * nadie podía hacer más rápido.
             */
            /*
             * Y de lo que TARDA LA COCINA, cuando el negocio lo sabe.
             *
             * A un sancocho de treinta y cinco minutos se le prometían los
             * veinte de todo el mundo, y el pedido entraba como «tarde» sin
             * que el cocinero hiciera nada mal. Cero para quien no lo declara
             * --una tienda, una droguería--, y entonces manda la base de
             * siempre.
             */
            $order->promised_minutes = $plazos->minutosPara(
                $distancias->kilometros(
                    $order->business?->latitude !== null ? (float) $order->business->latitude : null,
                    $order->business?->longitude !== null ? (float) $order->business->longitude : null,
                    $order->address?->latitude !== null ? (float) $order->address->latitude : null,
                    $order->address?->longitude !== null ? (float) $order->address->longitude : null,
                ),
                $order->minutosDeCocina(),
            );

            /*
             * Avisar al domiciliario, y solo a él.
             *
             * Por esta transición pasan dos caminos: el repartidor tomando el
             * pedido —que ya sabe que lo tomó— y el tendero asignándoselo, que
             * es el caso donde el aviso importa: alguien decide por él y hay que
             * decírselo. Se manda en ambos porque distinguirlos aquí complicaría
             * el código para ahorrar un aviso que, en el primer caso, confirma
             * lo que acaba de hacer.
             *
             * No puede ir por el canal del negocio: ahí lo verían los cinco
             * repartidores de la tienda como si fuera de cada uno.
             */
            Avisos::para(
                $domiciliary->user_id,
                'entrega_asignada',
                "Tienes una entrega nueva: pedido #{$order->orderSales_id}.",
                ['order_id' => $order->orderSales_id],
            );

            /*
             * Y al comprador, que es a quien le cambia el dia: a partir de aca
             * tiene sentido que mire por donde va. El aviso lleva el minutero
             * que se acaba de congelar, para no prometer un plazo distinto del
             * que se va a medir despues.
             */
            Avisos::para(
                $order->buyer->user_id,
                'pedido_en_camino',
                "Tu pedido salió de {$order->business->name}. Llega en unos {$order->promised_minutes} minutos."
                    ." Tu PIN de entrega es {$order->pin_entrega}: díselo al domiciliario cuando llegue.",
                ['order_id' => $order->orderSales_id],
            );

            /*
             * LO RECOGIÓ EN LA TIENDA. Un pedido para recoger no pasa por «en
             * camino»: no hay domiciliario. La tienda lo entrega en la mano y
             * lo cierra ella; antes sólo el domiciliario podía cerrar un
             * pedido, así que estos se quedaban abiertos para siempre.
             */
        } elseif ($order->state == 2 && $request->state == 4 && $order->pickup) {
            /*
             * CON EL CÓDIGO DEL CLIENTE: es la prueba de que quien está en el
             * mostrador es el dueño del pedido. Los pedidos de antes no tienen
             * código y se entregan como siempre.
             */
            if ($fallo = PinDeEntrega::comprobar($order, $request->input('pin'), enLaTienda: true)) {
                $estado = $fallo['status'];
                unset($fallo['status']);

                return response()->json($fallo, $estado);
            }

            $order->state = 4;
            $order->delivery_date = now();
            $order->ready_at ??= now();

            $cobros->registrar($order, $request->user()?->user_id);

            Avisos::para(
                $order->buyer->user_id,
                'pedido_entregado',
                "Recogiste tu pedido de {$order->business->name}. ¿Nos cuentas qué tal?",
                ['order_id' => $order->orderSales_id],
            );

            // Pedido entregado
        } elseif ($order->state == 3 && $request->state == 4) {
            /*
             * EL PIN SE LE PIDE AL DOMICILIARIO: es la prueba de que estuvo
             * frente al cliente. La política (`moverA`) ya no deja a nadie
             * más cerrar una entrega en camino; la comprobación de quién es
             * queda por si eso cambia, para no pedirle un PIN a quien no
             * está en la puerta.
             */
            $esElDomiciliario = $order->domiciliary
                && (int) $order->domiciliary->user_id === (int) $request->user()?->user_id;

            if ($esElDomiciliario && ($fallo = PinDeEntrega::comprobar($order, $request->input('pin')))) {
                $estado = $fallo['status'];
                unset($fallo['status']);

                return response()->json($fallo, $estado);
            }

            /*
             * CON QUÉ PAGÓ: el vuelto se calcula aquí y no en la app, para
             * que quede escrito lo mismo que el domiciliario vio.
             */
            if ($request->filled('paga_con')) {
                $pagaCon = (float) $request->input('paga_con');
                $cobrar = (float) $order->total;

                if ($pagaCon < $cobrar) {
                    return response()->json([
                        'message' => 'Con eso no alcanza: el pedido es de $'.number_format($cobrar, 0, ',', '.').'.',
                        'reason' => 'paga_con_insuficiente',
                    ], 422);
                }

                $order->cash_received = $pagaCon;
                $order->change_given = $pagaCon - $cobrar;
            }

            $order->state = 4;
            $order->delivery_date = now();

            /*
             * Pago en efectivo: se registra al entregar, porque es cuando el
             * domiciliario recibe la plata.
             *
             * Los importes salen de la orden, no se recalculan acá. Antes el
             * domicilio estaba quemado en 2000 (ignorando la tarifa real y los
             * pedidos pickup), el total restaba el domicilio en vez de sumarlo
             * y `amount` estaba fijo en 1.
             */
            /*
             * El cobro en efectivo, el apunte de quien tiene esa plata y el
             * estado de pago del pedido: los tres o ninguno. Vive en
             * `CobroContraEntrega` porque es lo unico de esta transicion que
             * mueve dinero, y tiene que ser identico si algun dia la entrega
             * se declara desde otro sitio.
             */
            $cobros->registrar($order, $request->user()?->user_id);

            /*
             * El aviso de entrega va DESPUES del cobro y antes del save, en la
             * misma rama: si el cobro reventara no habria entrega que anunciar.
             *
             * Sirve ademas de recordatorio para calificar, que es la unica
             * forma que tiene una tienda nueva de conseguir sus primeras
             * reseñas.
             */
            Avisos::para(
                $order->buyer->user_id,
                'pedido_entregado',
                "Tu pedido de {$order->business->name} fue entregado. ¿Nos cuentas qué tal?",
                ['order_id' => $order->orderSales_id],
            );
        } else {
            return response()->json(['message' => 'Transición de estado no permitida.'], 400);
        }

        $order->save();

        if ($avisarParaTomar) {
            AvisoDePedidoParaTomar::anunciar($order);
        }

        /*
         * Y se avisa al teléfono del comprador.
         *
         * Hasta ahora este cambio no salía de la base: no había evento, y la
         * app tampoco sondeaba ni recargaba al volver a la pantalla, así que el
         * seguimiento se quedaba clavado en "pedido recibido" hasta que la
         * persona cerraba la app entera. El domiciliario llegaba a la puerta
         * mientras la pantalla decía que la tienda seguía preparando.
         *
         * Va después del save y no interrumpe: si el servidor de websockets
         * está caído, el pedido ya avanzó y la app tiene su propio respaldo
         * recargando la lista.
         */
        try {
            broadcast(new OrderStatusUpdated($order));
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar el cambio de estado del pedido', [
                'order_id' => $order->orderSales_id,
                'error' => $e->getMessage(),
            ]);
        }

        /*
         * Y se traza la ruta del pedido, UNA sola vez en su vida.
         *
         * Va en la cola porque trazar es una llamada a Google con ocho
         * segundos de espera, y quien está esperando esta respuesta es el
         * tendero tocando «despachar» con una moto en la puerta.
         *
         * Si no llega --no hay red, falta la clave, la cola está parada-- no
         * pasa nada: la primera vez que alguien pida la ruta se traza y se
         * guarda ahí mismo. Por eso no se reintenta en bucle ni se avisa.
         */
        if ((int) $order->state === 3 && ! $order->route_polyline) {
            try {
                TrazarLaRutaDelPedido::dispatch((int) $order->orderSales_id);
            } catch (\Throwable $e) {
                Log::warning('No se pudo encolar el trazado de la ruta', [
                    'order_id' => $order->orderSales_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        /*
         * Comprobante del pedido entregado.
         *
         * Va DESPUÉS de guardar y dentro de un try: la entrega ya ocurrió y no
         * puede deshacerse porque falle el comprobante. Si algo sale mal queda
         * en el registro y `facturas:emitir` lo recupera después — al revés, un
         * domiciliario se quedaría sin poder cerrar su entrega por un problema
         * de papeleo.
         *
         * `emitirPara` es idempotente, así que un reintento del cliente o un
         * doble toque no producen dos comprobantes del mismo pedido.
         */
        if ((int) $order->state === 4) {
            try {
                app(FacturaService::class)->emitirPara((int) $order->orderSales_id);
            } catch (\Throwable $e) {
                Log::warning('No se pudo emitir el comprobante del pedido '.$order->orderSales_id, [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'message' => 'Estado de la orden actualizado',
            'order' => $order->load('details.product', 'buyer', 'business', 'address', 'payments'),
        ]);
    }
}
