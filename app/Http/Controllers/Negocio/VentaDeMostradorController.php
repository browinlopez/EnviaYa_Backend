<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\RegistrarVentaDeMostradorRequest;
use App\Http\Requests\Negocio\VentasDelDiaRequest;
use App\Models\Order\OrdersSales;
use App\Models\Order\OrdersSalesDetail;
use App\Models\Payment\Payment;
use App\Models\Product\ProductBusiness;
use App\Services\Inventario\InventarioV3;
use App\Services\Inventario\SinExistencias;
use App\Services\Ventas\CajaAutomatica;
use App\Support\PendienteEnV3;
use App\Support\PrecioDeLaLinea;
use App\Support\UnidadDeVenta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// La venta en el mostrador: una venta V3 `pos`, en la caja automática de la tienda (ADR-005 §2).
class VentaDeMostradorController extends Controller
{
    // La forma de pago de antes y su medio en `payment_methods` (los ids de la V3 son los de MySQL).
    private const MEDIOS = ['efectivo' => 1, 'transferencia' => 4];

    public function __construct(
        private readonly CajaAutomatica $caja,
        private readonly InventarioV3 $inventario,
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

        // El cobro con QR pasa por la pasarela: es del módulo de pagos (3.5).
        if ($forma === 'qr' && ! PendienteEnV3::listo(PendienteEnV3::PAGOS)) {
            return response()->json([
                'message' => 'El cobro con QR del mostrador todavía no está disponible. Cobra en efectivo o por transferencia.',
            ], 422);
        }

        $ids = collect($datos['lineas'])->pluck('products_id')->unique()->all();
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

        $lineas = [];

        foreach ($datos['lineas'] as $l) {
            $linea = $this->linea($surtido[$l['products_id']], $l);

            if ($linea instanceof JsonResponse) {
                return $linea;
            }

            $lineas[] = $linea;
        }

        $total = round(array_sum(array_column($lineas, 'importe')), 2);
        $recibido = isset($datos['cash_tendered']) ? (float) $datos['cash_tendered'] : null;

        if ($forma === 'efectivo' && $recibido !== null && $recibido > 0 && $recibido < $total) {
            return response()->json([
                'message' => 'Con eso no alcanza: la venta es de $'.number_format($total, 0, ',', '.').'.',
            ], 422);
        }

        try {
            $venta = DB::transaction(fn () => $this->guardar($request, $negocio, $lineas, $forma, $recibido));
        } catch (SinExistencias) {
            return response()->json([
                'message' => 'No tienes tantas existencias registradas de uno de esos productos. Corrige el saldo y vuelve a intentar.',
            ], 422);
        }

        return response()->json(['message' => 'Venta registrada', 'data' => $this->forma($venta)], 201);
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

            return $this->renglon($pb, $nombre, null, $cantidad, round($precio, 4), $precio * $cantidad);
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
        $cantidad = round(($porValor ? $plata / $precio : $pedida) * $factor, 3);
        $importe = $porValor ? $plata : round($precio * $pedida, 2);

        return $this->renglon($pb, $nombre, $porValor ? 'valor' : 'cantidad', $cantidad,
            PrecioDeLaLinea::unitario($importe, $cantidad), $importe);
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
            'unit_cost' => $pb->getRawOriginal('unit_cost'),
            'importe' => round($importe, 2),
        ];
    }

    // Venta, líneas, confirmación, descuento del kardex, pago y movimiento de caja, en ese orden.
    /** @param list<array<string, mixed>> $lineas */
    private function guardar(Request $request, int $negocio, array $lineas, string $forma, ?float $recibido): OrdersSales
    {
        $quien = (int) $request->user()?->user_id;
        $turno = $this->caja->turno($negocio, $quien);

        $venta = OrdersSales::create([
            'business_id' => $negocio,
            'created_by' => $quien,
            'channel' => 'pos',
            'fulfillment_type' => 'immediate',
            'status' => 'pending',
            'cash_register_session_id' => $turno,
        ]);

        foreach ($lineas as $l) {
            unset($l['importe']);
            OrdersSalesDetail::create($l + ['sale_id' => $venta->id, 'business_id' => $negocio]);
        }

        $venta->forceFill(['subtotal' => (string) DB::table('sale_items')->where('sale_id', $venta->id)->sum('line_total')])->save();
        $venta->forceFill(['status' => 'confirmed', 'confirmed_at' => now()])->save();

        foreach (OrdersSalesDetail::where('sale_id', $venta->id)->pluck('id') as $lineaId) {
            $this->inventario->reservar((int) $lineaId);
            $this->inventario->consumir((int) $lineaId, $quien);
        }

        $venta->refresh();
        $total = (float) $venta->total;

        if ($total > 0) {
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

    public function pago(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->forma($this->deMiTienda($request, $id))]);
    }

    // En la V3 el mostrador solo cobra en efectivo o transferencia: la venta ya quedó pagada.
    public function cancelar(Request $request, int $id): JsonResponse
    {
        $venta = $this->deMiTienda($request, $id);

        return response()->json(['message' => 'Ya pagó: la venta quedó anotada.', 'data' => $this->forma($venta)], 409);
    }

    public function delDia(VentasDelDiaRequest $request): JsonResponse
    {
        $datos = $request->validated();
        $dia = isset($datos['fecha']) ? Carbon::parse($datos['fecha']) : now();

        $ventas = OrdersSales::where('business_id', $this->negocio($request))
            ->where('channel', 'pos')
            ->where('status', 'completed')
            ->whereBetween('created_at', [$dia->copy()->startOfDay(), $dia->copy()->endOfDay()])
            ->with('details')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'data' => [
                'fecha' => $dia->toDateString(),
                'total' => round((float) $ventas->sum(fn (OrdersSales $v) => (float) $v->total), 2),
                'ventas' => $ventas->map(fn (OrdersSales $v) => $this->forma($v))->values(),
            ],
        ]);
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

        return [
            'venta_id' => (int) $v->id,
            'total' => (float) $v->total,
            'forma_de_pago' => $forma !== false ? $forma : 'efectivo',
            'estado_pago' => 'pagada',
            'qr_payload' => null,
            'qr_expira_at' => null,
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
