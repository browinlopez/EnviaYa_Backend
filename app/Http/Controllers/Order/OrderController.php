<?php

declare(strict_types=1);

namespace App\Http\Controllers\Order;

use App\Events\OrderStatusUpdated;
use App\Exceptions\CuponQueNoAplica;
use App\Exceptions\FalloDeLaPasarela;
use App\Http\Controllers\Concerns\ComprobarPertenencia;
use App\Http\Controllers\Controller;
use App\Http\Requests\Order\MoverPedidoRequest;
use App\Http\Resources\Pedido\PedidoResource;
use App\Jobs\TrazarLaRutaDelPedido;
use App\Models\Business;
use App\Models\Buyer\Buyer;
use App\Models\Chat\Message;
use App\Models\Chat\Preorden;
use App\Models\Domiciliary;
use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use App\Models\User\UserAddress;
use App\Rules\SaldoAUsar;
use App\Services\Ajustes;
use App\Services\ArmadoDelPedido;
use App\Services\AvisoDePedidoNuevo;
use App\Services\AvisoDePedidoParaTomar;
use App\Services\Avisos;
use App\Services\CancelacionDelPedido;
use App\Services\CobrosVencidos;
use App\Services\CuentaDeLaPreorden;
use App\Services\Devoluciones\SaldoAFavor;
use App\Services\EconomiaDelPedido;
use App\Services\Equipo\EmpleadoComoCliente;
use App\Services\FacturaService;
use App\Services\IntentoAnteriorDelCobro;
use App\Services\Inventario\VentaConInventario;
use App\Services\LiberacionDelCobroFallido;
use App\Services\MediosDePago;
use App\Services\Negocios\AdministradorDeLaTienda;
use App\Services\Negocios\HorarioDelNegocio;
use App\Services\PagoEnLinea;
use App\Services\PinDeEntrega;
use App\Services\PlazoPorDistancia;
use App\Services\PreordenDelChat;
use App\Services\RecordatorioDeProgramados;
use App\Services\ReglasDeDespacho;
use App\Services\TarifaPorDistancia;
use App\Services\Ventas\CicloDeLaVenta;
use App\Support\CorreoParaBold;
use App\Support\ErrorParaElCliente;
use App\Support\TiendaCerrada;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    use ComprobarPertenencia;

    public function store(
        Request $request,
        EconomiaDelPedido $economia,
        ArmadoDelPedido $armado,
        TarifaPorDistancia $distancias,
        PagoEnLinea $pasarela,
        LiberacionDelCobroFallido $liberacion,
        CobrosVencidos $cobros,
    ) {
        // La app nueva manda business_id / payment_method_id / quantity; el contrato de antes, los otros.
        if (! $request->filled('busines_id') && $request->filled('business_id')) {
            $request->merge(['busines_id' => $request->input('business_id')]);
        }

        if (! $request->filled('methods_id') && $request->filled('payment_method_id')) {
            $request->merge(['methods_id' => $request->input('payment_method_id')]);
        }

        $request->merge(['products' => collect($request->input('products', []))
            ->map(fn ($p) => [
                'product_id' => $p['product_id'] ?? null,
                'amount' => $p['amount'] ?? $p['quantity'] ?? null,
                'pedido_por' => $p['pedido_por'] ?? null,
                'requested_qty' => $p['requested_qty'] ?? null,
                'requested_value' => $p['requested_value'] ?? null,
            ])->all()]);

        // La app nueva no manda user_id; lo tomamos del token (negarCuentaAjena exige que coincida).
        if (! $request->filled('user_id') && $request->user()) {
            $request->merge(['user_id' => $request->user()->user_id]);
        }

        $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'busines_id' => 'required|integer|exists:businesses,id',
            'address_id' => 'required_if:pickup,false|nullable|integer',
            'products' => 'required|array|min:1',
            // Pagar una preorden repitiendo una línea se llevaría el doble al precio pactado.
            'products.*.product_id' => 'required|integer'.($request->filled('preorder_message_id') ? '|distinct' : ''),
            'products.*.amount' => 'required|integer|min:1|max:1000',
            'products.*.pedido_por' => 'sometimes|nullable|in:valor,cantidad',
            'products.*.requested_qty' => 'sometimes|nullable|numeric|min:0.001|max:5000',
            'products.*.requested_value' => 'sometimes|nullable|numeric|min:100|max:1000000',
            // Sin medio solo si pide usar el saldo: si al final no cubre todo, se pide abajo.
            'methods_id' => 'required_without:usar_saldo_a_favor|nullable|integer|exists:payment_methods,id',
            'payer' => 'nullable|array',
            // PSE va con la cédula real de quien paga; Nequi, con el celular donde se aprueba.
            'payer.document_type' => 'required_if:methods_id,4|nullable|in:'.implode(',', PagoEnLinea::DOCUMENTOS),
            'payer.document_number' => ['required_if:methods_id,4', 'nullable', 'string', 'regex:/^[0-9A-Za-z][0-9A-Za-z. -]{3,19}$/'],
            'payment_method' => 'required_if:methods_id,2,4,6|array',
            'payment_method.bank_code' => 'required_if:methods_id,4|nullable|integer|min:1',
            'payment_method.phone' => ['required_if:methods_id,6', 'nullable', 'regex:/^3[0-9]{9}$/'],
            'pickup' => 'sometimes|boolean',
            'pickup_time' => 'nullable|date',
            'is_scheduled' => 'sometimes|boolean',
            'delivery_date' => 'nullable|required_if:is_scheduled,true|date|after:now',
            'coupon_code' => 'sometimes|nullable|string|max:40',
            'expected_total' => 'sometimes|nullable|numeric|min:0',
            'cash_tendered' => 'sometimes|nullable|numeric|min:0|max:1000000',
            'preorder_message_id' => 'sometimes|nullable|integer',
            'usar_saldo_a_favor' => ['sometimes', 'nullable', new SaldoAUsar],
        ]);

        $conSaldoPedido = SaldoAFavor::tope($request->input('usar_saldo_a_favor')) > 0;

        if (! $request->filled('methods_id') && ! $conSaldoPedido) {
            throw ValidationException::withMessages(['methods_id' => 'Escoge cómo vas a pagar.']);
        }

        // Sin medio, el saldo tiene que cubrir todo: con el 9 el chequeo del saldo lo exige.
        $metodo = $request->filled('methods_id') ? (int) $request->methods_id : SaldoAFavor::METODO;

        if ($request->filled('methods_id') && ! $this->medioDisponible($metodo)) {
            return response()->json([
                'message' => 'Este método de pago no está disponible por el momento. Intenta con otro método.',
            ], 422);
        }

        // Se avisa antes de armar nada: con ese correo Bold rechazaría el cobro.
        $correo = $request->user()?->email;
        if (! $conSaldoPedido && in_array($metodo, PagoEnLinea::CON_PASARELA, true) && ! CorreoParaBold::valido($correo)) {
            return response()->json(['message' => CorreoParaBold::mensaje($correo), 'reason' => 'correo_invalido'], 422);
        }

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

        if (! $business->state) {
            return response()->json(['message' => 'Este negocio no está disponible.'], 422);
        }

        // También al pagar una preorden: confirmada en la tarde no se cobra con la tienda cerrada.
        if ($cerrada = TiendaCerrada::rechazo($business)) {
            return $cerrada;
        }

        $isPickup = (bool) ($request->pickup ?? false);
        $address = null;

        if (! $isPickup) {
            $address = UserAddress::find($request->address_id);

            if (! $address || (int) $address->user_id !== (int) $request->user_id) {
                return response()->json(['message' => 'Dirección no encontrada'], 404);
            }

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
                    'distance_km' => round((float) $km, 2),
                    'max_km' => (float) Ajustes::valor('operacion.radio_maximo_km'),
                ], 422);
            }
        }

        // El precio lo pone el servidor, no el carrito.
        [$prices, $missing, $surtido] = $economia->preciosDelServidor($request->products, (int) $business->id);

        if ($missing->isNotEmpty()) {
            return response()->json([
                'message' => 'Hay productos que ya no están disponibles en este negocio',
                'product_ids' => $missing->values(),
            ], 422);
        }

        // La preorden se cobra con sus líneas pactadas, no con las de la app: como en la cotización.
        $deLaApp = ! $request->filled('preorder_message_id');
        $deEmpleado = (bool) $request->attributes->get(EmpleadoComoCliente::COMPRA, false);

        // Todo pedido pasa por la tienda: se manda como preorden; el del empleado lo recoge él mismo.
        if ($deLaApp && config('pedidos.solo_con_preorden') && ! $deEmpleado) {
            return response()->json([
                'message' => 'Manda tu pedido a la tienda por el chat: ella lo revisa, lo confirma y ahí pagas.',
                'reason' => 'preorden_requerida',
            ], 409);
        }

        $sinPeso = $deLaApp ? $economia->lineasSinPeso($request->products, $surtido) : [];

        if ($sinPeso !== []) {
            return response()->json([
                'message' => 'Actualiza la app para comprar productos que se venden al peso.',
                'product_ids' => $sinPeso,
            ], 422);
        }

        if ($deLaApp && ($fuera = $economia->lineasQueNoSePuedenPedirAsi($request->products, $surtido)) !== null) {
            return response()->json($fuera, 422);
        }

        // La tienda que vende con inventario no recibe pedidos de lo agotado ni de más de lo que hay.
        if ($deLaApp
            && $falta = app(VentaConInventario::class)->faltante((int) $business->id, $request->products, $surtido)) {
            return self::agotado($falta);
        }

        $isScheduled = (bool) ($request->is_scheduled ?? false);
        $deliveryDate = null;

        if ($isScheduled) {
            $deliveryDate = Carbon::parse($request->delivery_date);

            if ($fuera = $this->fueraDeHorario($business, $deliveryDate)) {
                return $fuera;
            }
        }

        if ($cortado = $this->cobroCortado($buyer, (int) $business->id, $metodo, $cobros)) {
            return $cortado;
        }

        DB::beginTransaction();
        // Tras el commit no queda transacción propia: un rollBack ahí desharía la de quien nos llame.
        $abierta = true;
        $cobrando = false;

        try {
            $preorden = null;

            if ($request->filled('preorder_message_id')) {
                $preorden = app(PreordenDelChat::class)->paraPagar(
                    (int) $request->input('preorder_message_id'),
                    (int) $request->user_id,
                    (int) $business->id,
                    $request->products,
                );

                if (is_string($preorden)) {
                    DB::rollBack();

                    return PreordenDelChat::respuestaQueNoSePaga($preorden, (int) $request->input('preorder_message_id'));
                }

                app(PreordenDelChat::class)->soltarIntentoAnterior(
                    isset($preorden[1]['order_id']) ? (int) $preorden[1]['order_id'] : null,
                );
            }

            // El QR que quedó sin pagar devuelve créditos, cupón y reservas antes de calcular el nuevo.
            app(IntentoAnteriorDelCobro::class)->soltar((int) $buyer->id, (int) $business->id);

            $lineas = $request->products;

            if ($preorden !== null) {
                // La preorden se cobra con su propia cuenta, la misma que pinta la tarjeta del chat.
                $cuenta = app(CuentaDeLaPreorden::class)->cotizar(
                    $preorden[2],
                    $isPickup,
                    [
                        $address?->latitude !== null ? (float) $address->latitude : null,
                        $address?->longitude !== null ? (float) $address->longitude : null,
                        $address?->complex_id !== null ? (int) $address->complex_id : null,
                    ],
                    $request->input('coupon_code'),
                );

                if ($cuenta['faltantes']->isNotEmpty()) {
                    DB::rollBack();

                    return response()->json([
                        'message' => 'Hay productos que ya no están disponibles en este negocio',
                        'product_ids' => $cuenta['faltantes']->values(),
                    ], 422);
                }

                ['lineas' => $lineas, 'precios' => $prices, 'surtido' => $surtido, 'cifras' => $cifras] = $cuenta;

                // Lo que la tienda confirmó pudo agotarse mientras el cliente decidía pagar.
                if ($falta = app(VentaConInventario::class)->faltante((int) $business->id, $lineas, $surtido)) {
                    DB::rollBack();

                    return self::agotado($falta);
                }

                if ($cambio = $this->preordenRecotizada($preorden, $cifras)) {
                    return $cambio;
                }
            } else {
                $cifras = $economia->calcular(
                    $lineas,
                    $prices,
                    $request->input('coupon_code'),
                    (int) $request->user_id,
                    (int) $business->id,
                    $isPickup,
                    $business->latitude !== null ? (float) $business->latitude : null,
                    $business->longitude !== null ? (float) $business->longitude : null,
                    $address?->latitude !== null ? (float) $address->latitude : null,
                    $address?->longitude !== null ? (float) $address->longitude : null,
                    $surtido,
                    conjuntoDeEntrega: $address?->complex_id !== null ? (int) $address->complex_id : null,
                );
            }

            $esperado = $request->input('expected_total');

            if ($esperado !== null && abs((float) $esperado - $cifras['total']) > 1) {
                DB::rollBack();

                return response()->json([
                    'message' => 'El precio cambió mientras armabas el pedido.',
                    'expected' => (float) $esperado,
                    'total' => $cifras['total'],
                    'breakdown' => [
                        'subtotal' => $cifras['subtotal'],
                        'delivery' => $cifras['domicilio'],
                        'discount' => $cifras['descuento'],
                    ],
                ], 409);
            }

            // El saldo se valida aquí y se gasta con la cuenta bloqueada al armar: dos pedidos no lo pasan.
            $conSaldo = app(SaldoAFavor::class)->paraElPedido((int) $business->id, (int) $request->user_id,
                (float) $cifras['total'], $request->input('usar_saldo_a_favor'), $metodo);
            $metodo = $conSaldo > 0 && $conSaldo >= (float) $cifras['total'] ? SaldoAFavor::METODO : $metodo;

            // Con saldo el correo se mira aquí: si el saldo cubre todo, Bold no cobra nada.
            if (in_array($metodo, PagoEnLinea::CON_PASARELA, true) && ! CorreoParaBold::valido($correo)) {
                DB::rollBack();

                return response()->json(['message' => CorreoParaBold::mensaje($correo), 'reason' => 'correo_invalido'], 422);
            }

            $order = $armado->guardar(
                $buyer,
                (int) $business->id,
                $address,
                $metodo,
                $lineas,
                $prices,
                $cifras,
                $isScheduled,
                $deliveryDate,
                $isPickup,
                $request->pickup_time,
                (int) $request->user_id,
                $request->filled('cash_tendered') ? (float) $request->input('cash_tendered') : null,
                $surtido,
                $preorden !== null ? 'chat' : 'app',
                $conSaldo,
                $deEmpleado,
            );

            if ($preorden !== null) {
                app(PreordenDelChat::class)->marcarPagada($preorden[0], $preorden[1], (int) $order->id);
            }

            // El pedido y las filas del cobro se confirman antes de llamar a Bold (ADR-006 §2).
            $pago = in_array($metodo, PagoEnLinea::CON_PASARELA, true) && (float) $order->total > 0
                ? $pasarela->prepararCobro($order, $metodo, $request->input('payment_method'))
                : null;

            // Con el cobro abierto, la tarjeta dice «El cliente está pagando» y no «Pagado».
            if ($preorden !== null && $pago !== null) {
                app(PreordenDelChat::class)->refrescarPorVenta((int) $order->id);
            }

            DB::commit();
            $abierta = false;

            if ($pago !== null) {
                $cobrando = true;
                $pago = $pasarela->cobrar($pago, $request->input('payment_method'), $request->input('payer'));
                $cobrando = false;
            }
        } catch (\Throwable $e) {
            if ($cobrando && isset($pago) && self::sinRespuestaDeBold($e)) {
                return $this->cobroSinConfirmar($pago, $e);
            }

            return $this->noSeCreo($e, $abierta, $cobrando, $liberacion, $pago ?? null);
        }

        try {
            // Lo que espera el pago en línea no suena en la tienda: lo anuncia la confirmación de Bold.
            if (! $order->esperandoPago()) {
                AvisoDePedidoNuevo::anunciar($order);
            }
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar el pedido nuevo', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }

        return response()->json([
            'message' => 'Orden creada',
            'order' => new PedidoResource($order->loadMissing(PedidoResource::relaciones())),
            'bold_reference_id' => $pago?->intent?->provider_reference,
            // Con `status` la app distingue «no hubo cómo pagar» de «ya cobró en el acto».
            'action' => $pago === null ? null : [
                'qr_payload' => $pago->qr_payload,
                'redirect_url' => $pago->redirect_url,
                'status' => $pago->status === 'succeeded' ? 'approved' : 'running',
            ],
        ], 201);
    }

    /**
     * Si lo que se cobraría hoy no es lo que dice la tarjeta (venció una promoción, ya no es la
     * primera compra), no se cobra en silencio: la tarjeta se recotiza y el cliente la vuelve a ver.
     *
     * @param  array{0: Message, 1: array<string, mixed>, 2: Preorden}  $preorden
     * @param  array<string, mixed>  $cifras
     */
    private function preordenRecotizada(array $preorden, array $cifras): ?JsonResponse
    {
        // El cupón lo pone el cliente al pagar: la tarjeta no lo conoce y no cuenta como cambio.
        $sinCupon = round((float) $cifras['subtotal'] - min((float) $cifras['subtotal'], (float) $cifras['descuento'] - (float) $cifras['descuentoCupon']), 2);
        $prometido = (float) ($preorden[1]['total'] ?? $sinCupon);

        if (abs($prometido - $sinCupon) <= 1) {
            return null;
        }

        DB::rollBack();
        DB::transaction(function () use ($preorden) {
            $m = Message::whereKey($preorden[0]->id)->lockForUpdate()->first();
            if ($m !== null) {
                app(PreordenDelChat::class)->recotizar($m);
            }
        });

        return response()->json([
            'message' => 'El total de tu pedido cambió desde que lo armó el negocio. Revisa la tarjeta del chat.',
            'reason' => 'preorden_recotizada',
            // Con el mismo domicilio en los dos lados, «antes» y «ahora» difieren solo en lo que cambió.
            'expected' => round($prometido + (float) $cifras['domicilio'] - (float) $cifras['descuentoCupon'], 2),
            'total' => round((float) $cifras['total'], 2),
            'breakdown' => [
                'subtotal' => $cifras['subtotal'],
                'delivery' => $cifras['domicilio'],
                'discount' => $cifras['descuento'],
            ],
            'chat_id' => $preorden[0]->chat_id,
        ], 409);
    }

    // Sin respuesta, Bold pudo cobrar: un 502-504 o un corte de red no es un «no».
    /** @param  array{product_id: int, disponible: float, message: string}  $falta */
    private static function agotado(array $falta): JsonResponse
    {
        return response()->json([
            'message' => $falta['message'],
            'reason' => 'agotado',
            'product_ids' => [$falta['product_id']],
            'disponible' => $falta['disponible'],
        ], 422);
    }

    private static function sinRespuestaDeBold(\Throwable $e): bool
    {
        return $e instanceof ConnectionException
            || ($e instanceof FalloDeLaPasarela && in_array($e->estado(), [502, 503, 504], true));
    }

    // Un cobro cortado pudo salir: antes de cobrar otra vez se le pregunta a Bold por él.
    private function cobroCortado(Buyer $buyer, int $negocioId, int $metodo, CobrosVencidos $cobros): ?JsonResponse
    {
        $pago = in_array($metodo, PagoEnLinea::CON_PASARELA, true)
            ? Payment::query()
                ->join('sales as s', 's.id', '=', 'payments.sale_id')
                ->join('payment_intents as pi', 'pi.id', '=', 'payments.payment_intent_id')
                ->where('s.buyer_id', $buyer->id)
                ->where('s.business_id', $negocioId)
                ->where('s.status', 'draft')
                ->where('payments.status', 'pending')
                // Bold abrió el intento y el cobro nunca contestó: sin eso no hubo cobro que repetir.
                ->where('pi.status', 'active')
                ->whereNotExists(fn ($q) => $q->from('payment_transactions as t')
                    ->whereColumn('t.payment_intent_id', 'pi.id')
                    ->whereNotNull('t.response')
                    ->selectRaw('1'))
                ->orderByDesc('payments.id')
                ->first(['payments.*'])
            : null;

        if ($pago === null) {
            return null;
        }

        $intento = PaymentIntent::findOrFail($pago->payment_intent_id);

        return match ($cobros->antesDeReintentar($intento)) {
            CobrosVencidos::SIN_RESPUESTA => $this->cobroSinConfirmar(
                $pago, new \RuntimeException('El cobro anterior sigue sin respuesta de Bold.'),
            ),
            CobrosVencidos::COBRADO => response()->json([
                'message' => 'Orden creada',
                'order' => new PedidoResource(
                    OrdersSales::findOrFail($pago->sale_id)->loadMissing(PedidoResource::relaciones()),
                ),
                'bold_reference_id' => $intento->provider_reference,
                'action' => ['qr_payload' => null, 'redirect_url' => null, 'status' => 'approved'],
            ], 201),
            default => null,
        };
    }

    // El pago queda pendiente y escondido: si Bold cobró, el aviso o el barrido lo capturan.
    private function cobroSinConfirmar(Payment $pago, \Throwable $e): JsonResponse
    {
        Log::warning('Bold no contestó al cobrar: el pago queda pendiente', [
            'sale_id' => $pago->sale_id, 'payment_id' => $pago->id, 'error' => $e->getMessage(),
        ]);

        return response()->json([
            'message' => 'No pudimos confirmar el pago con el banco. Si te lo descontaron, tu pedido aparece solo '
                .'en unos minutos; si no, inténtalo de nuevo en un rato.',
            'reason' => 'cobro_sin_confirmar',
        ], 503);
    }

    private function noSeCreo(
        \Throwable $e,
        bool $abierta,
        bool $cobrando,
        LiberacionDelCobroFallido $liberacion,
        ?Payment $pago,
    ): JsonResponse {
        $this->deshacer($abierta, $cobrando, $liberacion, $pago, $e);

        if ($e instanceof FalloDeLaPasarela) {
            Log::warning('Bold no abrió el cobro del pedido', [
                'estado' => $e->estado(), 'codigo' => $e->codigo(), 'campo' => $e->campoRechazado(),
                // Sin lo que dijo Bold no hay cómo saber por qué ningún cobro abre.
                'respuesta' => mb_substr($e->getMessage(), 0, 500),
            ]);

            return response()->json(match ($e->campoRechazado()) {
                'correo' => ['message' => CorreoParaBold::mensaje(request()->user()?->email), 'reason' => 'correo_invalido'],
                'celular' => ['message' => 'Bold no aceptó ese celular. Revisa el número de Nequi o elige otro medio.',
                    'reason' => 'celular_invalido'],
                'documento' => ['message' => 'Bold no aceptó el documento. Revisa el tipo y el número, o elige otro medio.',
                    'reason' => 'documento_invalido'],
                default => ['message' => 'No pudimos iniciar el cobro, así que no creamos el pedido. '
                    .'Inténtalo de nuevo o elige pago en efectivo.', 'reason' => 'pasarela'],
            }, 422);
        }

        // QueryException y lo de vendor llevan datos en el mensaje: solo pasa lo nuestro.
        if ($e instanceof \RuntimeException) {
            // Muchos cupones fallidos seguidos llegan como 429, igual que en la cotización.
            return response()->json(
                ['message' => ErrorParaElCliente::mensaje($e, 'Error al crear la orden')],
                $e instanceof CuponQueNoAplica ? $e->estado : 422,
            );
        }

        report($e);

        return response()->json(['message' => 'Error al crear la orden'], 422);
    }

    // Antes del commit basta el rollBack; durante el cobro el pedido ya existe y hay que soltarlo.
    private function deshacer(
        bool $abierta,
        bool $cobrando,
        LiberacionDelCobroFallido $liberacion,
        ?Payment $pago,
        \Throwable $e,
    ): void {
        if ($abierta) {
            DB::rollBack();
        } elseif ($cobrando && $pago !== null) {
            $liberacion->liberar($pago, $e);
        }
    }

    private function medioDisponible(int $metodo): bool
    {
        // Apagado en el panel es apagado: ni una app vieja puede pedir con ese medio.
        return MediosDePago::disponible($metodo, request()->user()?->getKey());
    }

    public function cancel(Request $request, $id, CancelacionDelPedido $cancelaciones)
    {
        $usuario = $request->user();
        $order = OrdersSales::with('buyer')->sinBorrador()->find($id);

        if (! $order) {
            return response()->json(['message' => 'Pedido no encontrado'], 404);
        }

        if (! $order->buyer || (int) $order->buyer->user_id !== (int) $usuario->user_id) {
            return response()->json(['message' => 'Este pedido no es tuyo.'], 403);
        }

        $tarde = fn () => response()->json([
            'message' => 'Ya no se puede cancelar: el negocio empezó a prepararlo. Escríbele por el chat del pedido.',
        ], 422);

        if ($order->state !== OrdersSales::NUEVO) {
            return $tarde();
        }

        $hecho = $cancelaciones->cancelar($order, (int) $usuario->user_id, CancelacionDelPedido::COMPRADOR, $request->input('motivo'), [OrdersSales::NUEVO]);

        if ($hecho['cambio']) {
            return $tarde();
        }

        if ($hecho['ya_estaba']) {
            return response()->json(['message' => 'Este pedido ya estaba cancelado.', 'reason' => 'ya_cancelado'], 409);
        }

        return response()->json([
            'message' => 'Pedido cancelado.'.($hecho['aviso'] ? ' '.$hecho['aviso'] : ''),
            'order' => new PedidoResource($order->fresh(PedidoResource::relaciones())),
            'devolucion' => $hecho['devolucion'],
            'motivo' => $hecho['motivo'],
        ]);
    }

    public function updateStatus(
        MoverPedidoRequest $request,
        CicloDeLaVenta $ciclo,
        ReglasDeDespacho $reglas,
        TarifaPorDistancia $distancias,
        PlazoPorDistancia $plazos,
    ) {
        try {
            $respuesta = DB::transaction(function () use ($request, $ciclo, $reglas, $distancias, $plazos) {
                $order = OrdersSales::lockForUpdate()->sinBorrador()->find($request->order_id);

                return $this->moverPedido($request, $order, $ciclo, $reglas, $distancias, $plazos);
            });
        } catch (\RuntimeException $e) {
            return response()->json(['message' => ErrorParaElCliente::mensaje($e)], 422);
        }

        if (! $respuesta instanceof OrdersSales) {
            return $respuesta;
        }

        $this->despuesDeMover($respuesta, $request);

        return response()->json([
            'message' => 'Estado de la orden actualizado',
            'order' => $respuesta->fresh()?->load('details.product', 'buyer', 'business', 'address', 'payments'),
        ]);
    }

    private function moverPedido(
        MoverPedidoRequest $request,
        ?OrdersSales $order,
        CicloDeLaVenta $ciclo,
        ReglasDeDespacho $reglas,
        TarifaPorDistancia $distancias,
        PlazoPorDistancia $plazos,
    ): OrdersSales|JsonResponse {
        if (! $order) {
            return response()->json(['message' => 'Orden no encontrada'], 404);
        }

        $destino = (int) $request->state;
        $veredicto = Gate::inspect('moverA', [$order, $destino, $request->user_id]);

        if ($veredicto->denied()) {
            return response()->json(['message' => $veredicto->message()], 403);
        }

        $autor = (int) $request->user()?->user_id ?: null;
        $estado = $order->state;

        if ($estado === OrdersSales::NUEVO && $destino === OrdersSales::PREPARANDO) {
            $ciclo->aceptar($order, AdministradorDeLaTienda::quien($request)?->getKey());
            Avisos::para($order->buyer->user_id, 'pedido_aceptado', "{$order->business->name} aceptó tu pedido y lo está preparando.", ['order_id' => $order->id]);

            return $order;
        }

        if ($estado === OrdersSales::PREPARANDO && $destino === OrdersSales::EN_CAMINO) {
            return $this->despachar($request, $order, $ciclo, $reglas, $distancias, $plazos, $autor);
        }

        if ($estado === OrdersSales::PREPARANDO && $destino === OrdersSales::ENTREGADO && $order->pickup) {
            if ($fallo = PinDeEntrega::comprobar($order, $request->input('pin'), enLaTienda: true)) {
                return $this->fallo($fallo);
            }

            $ciclo->entregar($order, $autor);
            Avisos::para($order->buyer->user_id, 'pedido_entregado', "Recogiste tu pedido de {$order->business->name}. ¿Nos cuentas qué tal?", ['order_id' => $order->id]);

            return $order;
        }

        if ($estado === OrdersSales::EN_CAMINO && $destino === OrdersSales::ENTREGADO) {
            $esElDomiciliario = $order->domiciliary && (int) $order->domiciliary->user_id === (int) $autor;

            if ($esElDomiciliario && ($fallo = PinDeEntrega::comprobar($order, $request->input('pin')))) {
                return $this->fallo($fallo);
            }

            $pagaCon = $request->filled('paga_con') ? (float) $request->input('paga_con') : null;

            if ($pagaCon !== null && $pagaCon < $order->aCobrarEnLaPuerta()) {
                return response()->json([
                    'message' => 'Con eso no alcanza: hay que cobrar $'.number_format($order->aCobrarEnLaPuerta(), 0, ',', '.').'.',
                    'reason' => 'paga_con_insuficiente',
                ], 422);
            }

            $ciclo->entregar($order, $autor, $pagaCon, $esElDomiciliario ? 'pin_verified' : 'manual');
            Avisos::para($order->buyer->user_id, 'pedido_entregado', "Tu pedido de {$order->business->name} fue entregado. ¿Nos cuentas qué tal?", ['order_id' => $order->id]);

            return $order;
        }

        return response()->json(['message' => 'Transición de estado no permitida.'], 400);
    }

    private function despachar(
        MoverPedidoRequest $request,
        OrdersSales $order,
        CicloDeLaVenta $ciclo,
        ReglasDeDespacho $reglas,
        TarifaPorDistancia $distancias,
        PlazoPorDistancia $plazos,
        ?int $autor,
    ): OrdersSales|JsonResponse {
        if ($order->weighing_state === OrdersSales::POR_PESAR) {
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

        if ($impedimento = $reglas->impedimento($order, $domiciliary)) {
            return response()->json($impedimento, 422);
        }

        $direccion = $order->direccion;
        $minutos = $plazos->minutosPara(
            $distancias->kilometros(
                $order->business?->latitude !== null ? (float) $order->business->latitude : null,
                $order->business?->longitude !== null ? (float) $order->business->longitude : null,
                $direccion?->latitude !== null ? (float) $direccion->latitude : null,
                $direccion?->longitude !== null ? (float) $direccion->longitude : null,
            ),
            $order->minutosDeCocina(),
        );

        $ciclo->despachar($order, $domiciliary, $autor, $minutos);
        $order->refresh();

        Avisos::para($domiciliary->user_id, 'entrega_asignada', "Tienes una entrega nueva: pedido #{$order->id}.", ['order_id' => $order->id]);
        Avisos::para(
            $order->buyer->user_id,
            'pedido_en_camino',
            "Tu pedido salió de {$order->business->name}. Llega en unos {$order->promised_minutes} minutos."
                ." Tu PIN de entrega es {$order->pin_entrega}: díselo al domiciliario cuando llegue.",
            ['order_id' => $order->id],
        );

        return $order;
    }

    /** @param array{message: string, reason: string, status: int, intentos_restantes?: int} $fallo */
    private function fallo(array $fallo): JsonResponse
    {
        $estado = $fallo['status'];
        unset($fallo['status']);

        return response()->json($fallo, $estado);
    }

    private function despuesDeMover(OrdersSales $order, Request $request): void
    {
        $order->refresh();

        if ($order->state === OrdersSales::PREPARANDO && ! $order->pickup && ! RecordatorioDeProgramados::faltaMucho($order)
            && (int) $request->state === OrdersSales::PREPARANDO) {
            AvisoDePedidoParaTomar::anunciar($order);
        }

        try {
            broadcast(new OrderStatusUpdated($order));
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar el cambio de estado del pedido', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }

        // La ruta es de logística: se enciende al pasar su módulo.
        if ($order->state === OrdersSales::EN_CAMINO && ! $order->route_polyline) {
            TrazarLaRutaDelPedido::dispatch((int) $order->id);
        }

        // Un problema de papeleo no tumba la entrega: lo que falte lo recupera `facturas:emitir`.
        if ($order->state === OrdersSales::ENTREGADO) {
            try {
                app(FacturaService::class)->emitirPara((int) $order->id);
            } catch (\Throwable $e) {
                Log::warning('No se pudo emitir el comprobante del pedido '.$order->id, ['error' => $e->getMessage()]);
            }
        }
    }

    // La app manda la hora en UTC: se mira en la zona de la tienda y con su horario, si lo tiene.
    private function fueraDeHorario(Business $negocio, Carbon $cuando): ?JsonResponse
    {
        $horario = app(HorarioDelNegocio::class);

        if ($horario->tieneHorario((int) $negocio->getKey())) {
            if ($horario->abiertoAhora($negocio, $cuando)) {
                return null;
            }

            return response()->json([
                'message' => 'La tienda no atiende a esa hora. Elige una hora dentro de su horario.',
                'reason' => 'fuera_de_horario',
                'abre_de_nuevo' => $horario->abreDespuesDe($negocio, $cuando)?->toIso8601String(),
            ], 422);
        }

        $hora = (int) $cuando->copy()->setTimezone($negocio->timezone ?: config('app.timezone'))->format('G');

        if ($hora < 7 || $hora > 20) {
            return response()->json([
                'message' => 'Los pedidos programados solo se aceptan entre 7:00 AM y 9:00 PM',
            ], 422);
        }

        return null;
    }
}
