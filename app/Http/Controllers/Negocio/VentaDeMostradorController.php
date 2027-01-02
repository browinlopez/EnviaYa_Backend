<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Exceptions\DatafonoPorEscoger;
use App\Exceptions\DescuentoAgotado;
use App\Exceptions\FalloDeLaPasarela;
use App\Exceptions\NoSeFia;
use App\Exceptions\SinDatafono;
use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\CobrarConDatafonoRequest;
use App\Http\Requests\Negocio\RegistrarVentaDeMostradorRequest;
use App\Http\Requests\Negocio\VentasDelDiaRequest;
use App\Models\Order\OrdersSales;
use App\Models\Order\OrdersSalesDetail;
use App\Models\Payment\BoldTerminal;
use App\Models\Payment\Payment;
use App\Models\Product\ProductBusiness;
use App\Queries\CifrasDeLaTienda;
use App\Queries\DevueltoPorVenta;
use App\Services\Ajustes;
use App\Services\BoldDatafono;
use App\Services\CobroDeMostradorConDatafono;
use App\Services\CobroDeMostradorConQr;
use App\Services\CreditoDeTienda;
use App\Services\DescuentoPorPromocion;
use App\Services\DescuentosDeLaVenta;
use App\Services\Devoluciones\MismoDia;
use App\Services\FormasDePagoDelMostrador;
use App\Services\Inventario\InventarioV3;
use App\Services\Inventario\VentaConInventario;
use App\Services\Negocios\PermisosDelAdministrador;
use App\Services\PagoEnLinea;
use App\Services\Ventas\CajaAutomatica;
use App\Support\Pesos;
use App\Support\PrecioDeLaLinea;
use App\Support\UnidadDeVenta;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// La venta en el mostrador: una venta V3 `pos`, en la caja automática de la tienda (ADR-005 §2).
class VentaDeMostradorController extends Controller
{
    // La forma de pago de antes y su medio en `payment_methods` (los ids de la V3 son los de MySQL).
    private const MEDIOS = ['efectivo' => 1, 'transferencia' => 4, 'qr' => 5, 'datafono' => PagoEnLinea::DATAFONO,
        'fiado' => CreditoDeTienda::METODO];

    private const PROMO_AGOTADA = 'Una promoción se acaba de agotar. Anota la venta otra vez para cobrarla sin ella.';

    private const ESTADOS_DEL_PAGO = ['pending' => 'esperando', 'succeeded' => 'pagada', 'failed' => 'rechazada', 'cancelled' => 'cancelada'];

    public function __construct(
        private readonly CajaAutomatica $caja,
        private readonly InventarioV3 $inventario,
        private readonly CobroDeMostradorConQr $qr,
        private readonly DescuentoPorPromocion $promociones,
        private readonly DescuentosDeLaVenta $descuentos,
        private readonly VentaConInventario $conInventario,
        private readonly CobroDeMostradorConDatafono $datafono,
        private readonly FormasDePagoDelMostrador $formas,
        private readonly CreditoDeTienda $creditos,
    ) {}

    private function negocio(Request $request): int
    {
        return (int) $request->attributes->get('busines_id');
    }

    public function registrar(RegistrarVentaDeMostradorRequest $request): JsonResponse
    {
        $datos = $request->validated();
        $negocio = $this->negocio($request);
        $forma = $datos['forma_de_pago'] ?? 'efectivo';

        if (! FormasDePagoDelMostrador::encendida($forma, $this->vendedor($request))
            || ($forma === 'fiado' && ! PermisosDelAdministrador::tiene($request, 'fiado'))) {
            return $this->formaApagada();
        }

        $armada = $this->armar($negocio, $datos['lineas']);

        if ($armada instanceof JsonResponse) {
            return $armada;
        }

        [$lineas, $cifras] = $armada;
        $total = $cifras['total'];
        $recibido = isset($datos['cash_tendered']) ? (float) $datos['cash_tendered'] : null;

        // Una venta en $0 quedaría completada sin pago: no se anota.
        if ($total < 100) {
            return response()->json(['message' => 'La venta no puede quedar en $0. Revisa los precios.'], 422);
        }

        if ($forma === 'efectivo' && $recibido !== null && $recibido > 0 && $recibido < $total) {
            return response()->json([
                'message' => 'Con eso no alcanza: la venta es de $'.number_format($total, 0, ',', '.').'.',
            ], 422);
        }

        try {
            if ($forma === 'qr') {
                return $this->conQr($request, $negocio, $lineas, $cifras);
            }

            if ($forma === 'datafono') {
                $id = $datos['datafono_id'] ?? null;

                return $this->conDatafono($request, $negocio, $lineas, $cifras, $id === null ? null : (int) $id, $datos['medio'] ?? 'qr');
            }

            // Sin inventario el saldo no frena el mostrador (ADR-005): un negativo pide actualizar.
            $cliente = isset($datos['cliente_id']) ? (int) $datos['cliente_id'] : null;
            $venta = DB::transaction(fn () => $this->guardar($request, $negocio, $lineas, $cifras, $forma, $recibido, $cliente));
        } catch (DescuentoAgotado) {
            return response()->json(['message' => self::PROMO_AGOTADA], 422);
        } catch (NoSeFia $e) {
            // El fiado que pasa el cupo: la transacción se deshace y no queda venta ni cargo.
            return response()->json(['message' => $e->getMessage(), 'code' => 'fiado'], 422);
        }

        return response()->json(['message' => 'Venta registrada', 'data' => $this->forma($venta)], 201);
    }

    // Solo lo que el Administrador tiene encendido para quien vende, y el datáfono si la tienda tiene.
    public function formasDePago(Request $request): JsonResponse
    {
        $formas = $this->formas->para($this->negocio($request), $this->vendedor($request));
        // Fiar es de quien tiene «Fiado»: el administrador sin él no ve esa forma.
        if (! PermisosDelAdministrador::tiene($request, 'fiado')) {
            $formas = array_values(array_filter($formas, fn (array $f) => $f['forma'] !== 'fiado'));
        }

        return response()->json(['data' => $formas]);
    }

    private function vendedor(Request $request): ?int
    {
        $id = $request->user()?->user_id;

        return $id === null ? null : (int) $id;
    }

    private function formaApagada(): JsonResponse
    {
        return response()->json(['message' => FormasDePagoDelMostrador::APAGADA, 'code' => 'forma_apagada'], 422);
    }

    // Lo que costará la venta antes de anotarla: la pantalla enseña el mismo descuento que se cobra.
    public function cotizar(RegistrarVentaDeMostradorRequest $request): JsonResponse
    {
        $armada = $this->armar($this->negocio($request), $request->validated()['lineas']);

        if ($armada instanceof JsonResponse) {
            return $armada;
        }

        $cifras = $armada[1];

        return response()->json(['data' => [
            'subtotal' => $cifras['subtotal'],
            'descuento' => $cifras['descuento'],
            'total' => $cifras['total'],
            'promociones' => $cifras['promociones'],
        ]]);
    }

    /**
     * @param  list<array<string, mixed>>  $pedidas
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}|JsonResponse
     */
    private function armar(int $negocio, array $pedidas): array|JsonResponse
    {
        $ids = collect($pedidas)->pluck('products_id')->unique()->all();
        $surtido = ProductBusiness::with('product:id,name')
            ->where('business_id', $negocio)
            ->whereIn('product_id', $ids)
            ->where('is_active', true)
            ->get()
            ->keyBy('product_id');

        $faltan = collect($ids)->reject(fn ($id) => $surtido->has($id))->values();

        if ($faltan->isNotEmpty()) {
            return response()->json(['message' => 'Hay productos que no están en tu negocio.', 'product_ids' => $faltan], 422);
        }

        if ($falta = $this->conInventario->faltante($negocio, $this->porProducto($pedidas), $surtido)) {
            return response()->json([
                'message' => $falta['message'], 'reason' => 'agotado',
                'product_ids' => [$falta['product_id']], 'disponible' => $falta['disponible'],
            ], 422);
        }

        $lineas = [];

        foreach ($pedidas as $l) {
            $linea = $this->linea($surtido[$l['products_id']], $l);

            if ($linea instanceof JsonResponse) {
                return $linea;
            }

            $lineas[] = $linea;
        }

        return [$lineas, $this->cifras($negocio, $pedidas, $surtido, round(array_sum(array_column($lineas, 'importe')), 2))];
    }

    // El mismo producto en dos líneas cuenta junto: cada una cabía y juntas pasaban de lo que hay.
    /**
     * @param  list<array<string, mixed>>  $pedidas
     * @return list<array<string, mixed>>
     */
    private function porProducto(array $pedidas): array
    {
        $juntas = [];

        foreach ($pedidas as $l) {
            $id = (int) $l['products_id'];
            $j = $juntas[$id] ?? ['product_id' => $id, 'amount' => 0, 'requested_qty' => 0.0, 'pedido_por' => 'valor'];
            $j['amount'] += (int) ($l['amount'] ?? 1);

            // Por plata solo se mira que quede algo; con una línea por peso, manda la suma del peso.
            if (($l['pedido_por'] ?? null) !== 'valor') {
                $j['pedido_por'] = 'cantidad';
                $j['requested_qty'] += (float) ($l['requested_qty'] ?? 0);
            }

            $juntas[$id] = $j;
        }

        return array_values($juntas);
    }

    // Decisión del dueño (2026-12-06): la promoción también rebaja el mostrador, con el mismo motor.
    /**
     * @param  list<array<string, mixed>>  $pedidas
     * @param  Collection<int, ProductBusiness>  $surtido
     * @return array<string, mixed>
     */
    private function cifras(int $negocio, array $pedidas, Collection $surtido, float $subtotal): array
    {
        // El precio que el dueño cambió a mano ya es su rebaja: la promoción no se suma encima.
        $conPrecioDeLista = array_filter($pedidas, fn (array $l) => ! isset($l['price'])
            || (float) $l['price'] === (float) $surtido[$l['products_id']]->price);
        $lineas = array_map(fn (array $l) => ['product_id' => (int) $l['products_id'], 'amount' => (int) ($l['amount'] ?? 1),
            'pedido_por' => UnidadDeVenta::esPeso($surtido[$l['products_id']]->sale_unit) ? 'peso' : null], array_values($conPrecioDeLista));
        $promo = $this->promociones->paraElCarrito($negocio, $lineas, $surtido->map(fn (ProductBusiness $p) => $p->price));
        $descuento = round(min($subtotal, (float) $promo['descuento']), 2);

        return [
            'subtotal' => $subtotal,
            'descuento' => $descuento,
            'total' => round($subtotal - $descuento, 2),
            'promociones' => $promo['aplicadas'],
            'cupon' => null,
            'descuentoCupon' => 0.0,
        ];
    }

    // ADR-006: la venta QR espera abierta, sin tocar el kardex; Bold la confirma y la cierra.
    /**
     * @param  list<array<string, mixed>>  $lineas
     * @param  array<string, mixed>  $cifras
     */
    private function conQr(Request $request, int $negocio, array $lineas, array $cifras): JsonResponse
    {
        $quien = (int) $request->user()?->user_id;
        $venta = DB::transaction(fn () => $this->abrirVenta($negocio, $quien, $lineas, $cifras, true));

        try {
            // Sin transacción alrededor: el cobro confirma sus filas antes de llamar a Bold.
            $this->qr->cobrar($venta);
        } catch (\RuntimeException|ConnectionException $e) {
            // Un QR que no llegó a la pantalla nadie lo pudo pagar: cancelarlo es seguro aun con un corte.
            Log::warning('No se pudo generar el QR del mostrador', ['venta' => $venta->id, 'error' => $e->getMessage()]);
            $this->qr->cancelar($venta, $quien);

            return response()->json(['message' => 'No pudimos generar el código QR. Cobra en efectivo o inténtalo otra vez.'], 422);
        }

        return response()->json(['message' => 'Muéstrale el código al cliente', 'data' => $this->forma($venta->fresh() ?? $venta)], 201);
    }

    // Como el QR: la venta espera abierta y el aviso firmado de Bold la cierra (referencia MDT-).
    /**
     * @param  list<array<string, mixed>>  $lineas
     * @param  array<string, mixed>  $cifras
     */
    private function conDatafono(Request $request, int $negocio, array $lineas, array $cifras, ?int $datafonoId, string $medio): JsonResponse
    {
        try {
            $datafono = $this->datafono->escoger($negocio, $datafonoId);
        } catch (\RuntimeException $e) {
            return $this->noSeEnvio($e, $negocio);
        }

        $quien = (int) $request->user()?->user_id;
        $venta = DB::transaction(fn () => $this->abrirVenta($negocio, $quien, $lineas, $cifras, true));

        try {
            $this->datafono->cobrar($venta, $datafono, $medio);
        } catch (\RuntimeException|ConnectionException $e) {
            // Bold no lo recibió y nadie lo pudo pagar: se cancela y la tienda cobra de otra forma.
            Log::warning('No se pudo enviar al datáfono la venta del mostrador', ['venta' => $venta->id, 'error' => $e->getMessage()]);
            $this->qr->cancelar($venta, $quien);

            return $this->noSeEnvio($e, $negocio);
        }

        return response()->json(['message' => 'Enviado al datáfono', 'data' => $this->forma($venta->fresh() ?? $venta)], 201);
    }

    // Tras un rechazo, o con el otro medio: la misma venta va otra vez al datáfono.
    public function cobroDatafono(CobrarConDatafonoRequest $request, int $id): JsonResponse
    {
        $venta = $this->deMiTienda($request, $id);
        $negocio = $this->negocio($request);

        if ($venta->status !== 'pending') {
            return response()->json(['message' => $venta->status === 'cancelled'
                ? 'La venta ya estaba cancelada: anótala otra vez.' : 'Ya pagó: la venta quedó anotada.', 'data' => $this->forma($venta)], 409);
        }

        // Apagado mientras la venta esperaba: no se reenvía y la tienda cobra de otra forma.
        if (! FormasDePagoDelMostrador::encendida('datafono', $this->vendedor($request))) {
            return $this->formaApagada();
        }

        try {
            $this->datafono->cobrar($venta, $this->datafono->escoger($negocio, $request->datafono()), $request->medio());
        } catch (\RuntimeException|ConnectionException $e) {
            return $this->noSeEnvio($e, $negocio);
        }

        return response()->json(['message' => 'Enviado al datáfono', 'data' => $this->forma($venta->fresh() ?? $venta)], 201);
    }

    private function noSeEnvio(\Throwable $e, int $negocio): JsonResponse
    {
        return match (true) {
            $e instanceof SinDatafono => response()->json(['message' => $e->getMessage(), 'code' => 'sin_datafono'], 422),
            $e instanceof DatafonoPorEscoger => response()->json(['message' => $e->getMessage(), 'code' => 'datafono_por_escoger',
                'reason' => 'escoger_datafono',
                'datafonos' => $this->datafono->datafonos($negocio)->map(fn (BoldTerminal $d) => ['id' => (int) $d->id, 'name' => $d->nombre()])->values()], 422),
            $e instanceof FalloDeLaPasarela && $e->codigo() === 'AP003' => response()->json(['message' => BoldDatafono::MEDIO_NO_ACTIVO,
                'code' => 'medio_no_activo'], 422),
            $e instanceof FalloDeLaPasarela => response()->json(['message' => BoldDatafono::porQue($e->codigo()), 'code' => 'bold'], 422),
            $e instanceof ConnectionException => response()->json(['message' => BoldDatafono::porQue(null), 'code' => 'bold'], 422),
            default => response()->json(['message' => $e->getMessage()], 422),
        };
    }

    /**
     * @param  list<array<string, mixed>>  $lineas
     * @param  array<string, mixed>  $cifras
     */
    private function abrirVenta(int $negocio, int $quien, array $lineas, array $cifras, bool $conBold = false): OrdersSales
    {
        $venta = OrdersSales::create([
            'business_id' => $negocio,
            'created_by' => $quien,
            'channel' => 'pos',
            'fulfillment_type' => 'immediate',
            'status' => 'pending',
            'cash_register_session_id' => $this->caja->turno($negocio, $quien),
        ]);

        foreach ($lineas as $l) {
            unset($l['importe']);
            OrdersSalesDetail::create($l + ['sale_id' => $venta->id, 'business_id' => $negocio]);
        }

        $venta->forceFill(['subtotal' => (string) DB::table('sale_items')->where('sale_id', $venta->id)->sum('line_total')]);
        $venta->forceFill(['discount' => (string) $this->descuentos->guardar($venta, $cifras)])->save();
        $venta->refresh();

        // QR y datáfono pasan por VeciPa'Ya: llevan el 1,5 % en pesos enteros (#228); Bold lo paga ella.
        if ($conBold) {
            $tasa = (float) Ajustes::valor('operacion.comision_plataforma');
            $venta->forceFill(['platform_fee' => round((float) $venta->total * $tasa)])->save();
        }

        return $venta;
    }

    /**
     * @param  array<string, mixed>  $l
     * @return array<string, mixed>|JsonResponse
     */
    private function linea(ProductBusiness $pb, array $l): array|JsonResponse
    {
        $unidad = $pb->sale_unit;
        $precio = isset($l['price']) ? (float) $l['price'] : (float) $pb->price;
        $nombre = (string) ($pb->product->name ?? '');
        $factor = $pb->factorDeLaUnidad();

        if (! UnidadDeVenta::esPeso($unidad)) {
            $cantidad = (float) ($l['amount'] ?? 1);

            // Al 100, como el pedido (`Pesos`): el cliente paga cifras redondas y Bold no cobra centavos.
            $importe = (float) Pesos::linea($precio, $cantidad);

            return $this->renglon($pb, $nombre, null, $cantidad, PrecioDeLaLinea::unitario($importe, $cantidad), $importe);
        }

        $porValor = ($l['pedido_por'] ?? null) === 'valor';

        if ($porValor && ! $pb->por_valor) {
            return response()->json([
                'message' => "«{$nombre}» no se vende por valor. Márcalo en su ficha o véndelo por peso.",
                'product_ids' => [(int) $pb->product_id],
            ], 422);
        }

        $plata = (float) ($l['requested_value'] ?? 0);
        $pedida = (float) ($l['requested_qty'] ?? 0);

        if ($porValor && ($plata <= 0 || $precio <= 0)) {
            return response()->json(['message' => "Falta cuánto de «{$nombre}»."], 422);
        }

        if (! $porValor && ($pedida <= 0 || $pedida > UnidadDeVenta::maximo($unidad))) {
            return response()->json(['message' => "Revisa la cantidad de «{$nombre}»."], 422);
        }

        // En la V3 la cantidad va en la unidad del kardex (gramos para la libra).
        $importe = (float) Pesos::alCien($porValor ? $plata : $precio * $pedida);
        [$unitario, $cantidad] = PrecioDeLaLinea::pactado($importe, round(($porValor ? $importe / $precio : $pedida) * $factor, 3));

        return $this->renglon($pb, $nombre, $porValor ? 'valor' : 'cantidad', $cantidad, $unitario, $importe);
    }

    /** @return array<string, mixed> */
    private function renglon(ProductBusiness $pb, string $nombre, ?string $por, float $cantidad, float $unitario, float $importe): array
    {
        return [
            'business_product_id' => $pb->id,
            'product_id' => (int) $pb->product_id,
            'product_name' => $nombre !== '' ? $nombre : 'Producto',
            'sale_unit' => $pb->unidadEnLaV3(),
            'quantity' => $cantidad,
            'requested_quantity' => $por !== null ? $cantidad : null,
            'requested_by_unit' => $por,
            'unit_price' => $unitario,
            'unit_cost' => $pb->costoDeLaVenta(),
            'importe' => round($importe, 2),
        ];
    }

    // Venta, líneas, confirmación, descuento del kardex, pago y movimiento de caja, en ese orden.
    /**
     * @param  list<array<string, mixed>>  $lineas
     * @param  array<string, mixed>  $cifras
     */
    private function guardar(Request $request, int $negocio, array $lineas, array $cifras, string $forma, ?float $recibido, ?int $cliente = null): OrdersSales
    {
        $quien = (int) $request->user()?->user_id;
        $venta = $this->abrirVenta($negocio, $quien, $lineas, $cifras);

        // Fiado: la venta queda a nombre del cliente, así sale en su libro y en sus compras.
        $comprador = $forma === 'fiado' && $cliente !== null ? DB::table('buyers')->where('user_id', $cliente)->value('id') : null;

        if ($comprador !== null) {
            $venta->forceFill(['buyer_id' => (int) $comprador])->save();
        }
        $turno = (int) $venta->cash_register_session_id;
        $venta->forceFill(['status' => 'confirmed', 'confirmed_at' => now()])->save();

        foreach (OrdersSalesDetail::where('sale_id', $venta->id)->pluck('id') as $lineaId) {
            $this->inventario->venderEnMostrador((int) $lineaId, $quien);
        }

        $venta->refresh();
        $total = (float) $venta->total;

        if ($total > 0 && $forma === 'fiado' && $cliente !== null) {
            // Sin pago a la caja: lo fiado no entra al efectivo del Cierre.
            $this->creditos->fiarEnElMostrador($venta, $cliente, $quien);
        } elseif ($total > 0) {
            $efectivo = $forma === 'efectivo';
            $pago = Payment::create([
                'sale_id' => $venta->id,
                'business_id' => $negocio,
                'payment_method_id' => self::MEDIOS[$forma] ?? self::MEDIOS['efectivo'],
                'amount' => $total,
                'currency' => $venta->currency,
                'status' => 'succeeded',
                'paid_at' => now(),
                'idempotency_key' => 'mostrador:'.$venta->id,
                'cash_tendered' => $efectivo && $recibido !== null && $recibido >= $total ? $recibido : null,
            ]);

            if ($efectivo) {
                DB::table('cash_register_movements')->insert([
                    'cash_register_session_id' => $turno,
                    'business_id' => $negocio,
                    'payment_id' => $pago->id,
                    'movement_type' => 'sale',
                    'amount_delta' => $total,
                    'event_key' => 'venta:'.$venta->id,
                    'created_by' => $quien,
                    'created_at' => now(),
                ]);
            }
        }

        $venta->forceFill(['status' => 'completed', 'completed_at' => now()])->save();

        return $venta->fresh() ?? $venta;
    }

    // Si sigue esperando se le pregunta a Bold: en local el aviso nunca llega y en producción tarda.
    public function pago(Request $request, int $id): JsonResponse
    {
        $venta = $this->deMiTienda($request, $id);
        $this->consultar($venta);

        return response()->json(['data' => $this->forma($venta->fresh() ?? $venta)]);
    }

    // Solo se cancela el QR que espera; antes se pregunta a Bold, puede que justo haya pagado.
    public function cancelar(Request $request, int $id): JsonResponse
    {
        $venta = $this->deMiTienda($request, $id);
        $this->consultar($venta);
        $venta = $venta->fresh() ?? $venta;

        // Rechazado o vencido, el QR ya anuló la venta: cancelar otra vez no es «ya pagó».
        if ($venta->status === 'cancelled') {
            return response()->json(['message' => 'La venta ya estaba cancelada: no se cobró.', 'data' => $this->forma($venta)]);
        }

        if ($venta->status !== 'pending') {
            return response()->json(['message' => 'Ya pagó: la venta quedó anotada.', 'data' => $this->forma($venta)], 409);
        }

        $this->qr->cancelar($venta, (int) $request->user()?->user_id);

        return response()->json(['message' => 'Venta cancelada']);
    }

    public function delDia(VentasDelDiaRequest $request): JsonResponse
    {
        $datos = $request->validated();
        $dia = isset($datos['fecha']) ? Carbon::parse($datos['fecha']) : now();

        $negocioId = $this->negocio($request);
        $base = OrdersSales::where('business_id', $negocioId)
            ->where('channel', 'pos')
            ->where('status', 'completed')
            ->whereBetween('created_at', [$dia->copy()->startOfDay(), $dia->copy()->endOfDay()]);
        $total = round((float) (clone $base)->sum('total'), 2);
        $devueltoHoy = CifrasDeLaTienda::devueltoDelMostrador($negocioId, $dia->copy()->startOfDay(), $dia->copy()->endOfDay());
        $consulta = (clone $base)->with(['details', 'buyer.user:id,name'])->orderByDesc('created_at')->orderByDesc('id');

        $paginas = null;
        if (isset($datos['pagina'])) {
            $pagina = $consulta->paginate((int) ($datos['por_pagina'] ?? 20), ['*'], 'pagina', (int) $datos['pagina']);
            $ventas = collect($pagina->items());
            $paginas = ['pagina' => $pagina->currentPage(), 'ultima_pagina' => $pagina->lastPage(), 'cuantas' => $pagina->total()];
        } else {
            $ventas = $consulta->get();
        }

        // Lo devuelto y si aún se puede devolver: lo usa la lista del Mostrador de la app.
        $devuelto = DevueltoPorVenta::de($ventas->map(fn (OrdersSales $v) => (int) $v->id)->all());
        $mismoDia = app(MismoDia::class);
        $cierreDeHoy = $mismoDia->ultimoCierre($negocioId);

        return response()->json([
            'data' => [
                'fecha' => $dia->toDateString(),
                'total' => $total,
                // Lo devuelto hoy de ventas del Mostrador: «Hoy llevas» va ya sin eso.
                'devuelto' => $devueltoHoy,
                'total_neto' => round($total - $devueltoHoy, 2),
                'ventas' => $ventas->map(fn (OrdersSales $v) => $this->forma($v) + [
                    'devuelto_plata' => $devuelto[(int) $v->id]['plata'] ?? 0.0,
                    'devuelto_saldo' => $devuelto[(int) $v->id]['saldo'] ?? 0.0,
                    'total_despues' => round(max(0.0, (float) $v->total - ($devuelto[(int) $v->id]['plata'] ?? 0.0)), 2),
                    'se_puede_devolver' => $mismoDia->sePuede(CarbonImmutable::parse($v->created_at), $cierreDeHoy),
                ])->values(),
            ] + ($paginas ?? []),
        ]);
    }

    // El datáfono no tiene la consulta del QR: cada cobro se pregunta por su lado.
    private function consultar(OrdersSales $venta): void
    {
        if ((int) $venta->pago?->payment_method_id === PagoEnLinea::DATAFONO) {
            $this->datafono->consultar($venta);

            return;
        }

        $this->qr->consultar($venta);
    }

    private function fiadoA(OrdersSales $v): ?string
    {
        // La lista del día ya trae al comprador: así no se pregunta venta por venta.
        if ($v->buyer_id !== null && $v->relationLoaded('buyer')) {
            return (string) $v->buyer?->user?->name;
        }

        return $v->buyer_id === null ? null : (string) DB::table('buyers')->join('users', 'users.id', '=', 'buyers.user_id')
            ->where('buyers.id', $v->buyer_id)->value('users.name');
    }

    private function deMiTienda(Request $request, int $id): OrdersSales
    {
        return OrdersSales::where('business_id', $this->negocio($request))->where('channel', 'pos')->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function forma(OrdersSales $v): array
    {
        $v->loadMissing('details');
        $pago = $v->pago;
        $forma = array_search((int) $pago?->payment_method_id, self::MEDIOS, true);
        $recibido = $pago?->cash_tendered !== null ? (float) $pago->cash_tendered : null;
        $estado = self::ESTADOS_DEL_PAGO[$pago->status ?? 'succeeded'] ?? 'pagada';
        $conDatafono = (int) $pago?->payment_method_id === PagoEnLinea::DATAFONO ? CobroDeMostradorConDatafono::delPago($pago) : null;

        return [
            'venta_id' => (int) $v->id,
            'subtotal' => (float) $v->subtotal,
            'descuento' => (float) $v->discount,
            'total' => (float) $v->total,
            'forma_de_pago' => $forma !== false ? $forma : 'efectivo',
            'estado_pago' => $estado,
            'qr_payload' => $estado === 'esperando' ? $pago?->qr_payload : null,
            'qr_expira_at' => $pago?->qr_expires_at?->toIso8601String(),
            // Solo la venta con datáfono suma `datafono` y `medio`: la forma de las demás está congelada.
        ] + ($conDatafono ?? []) + ($forma === 'fiado' ? ['fiado_a' => $this->fiadoA($v)] : []) + [
            'cash_tendered' => $recibido,
            'change_given' => $recibido !== null ? round($recibido - (float) $v->total, 2) : null,
            'vendida_at' => ($v->completed_at ?? $v->created_at)?->toIso8601String(),
            'lineas' => $v->details->map(fn (OrdersSalesDetail $l) => [
                'products_id' => (int) $l->product_id,
                'nombre' => $l->product_name,
                'sale_unit' => $l->sale_unit,
                'pedido_por' => $l->pedido_por,
                'cantidad' => (float) ($l->alPeso() ? $l->qty_requested : $l->amount),
                'line_total' => (float) $l->getRawOriginal('line_total'),
            ])->values(),
        ];
    }
}
