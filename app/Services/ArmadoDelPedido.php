<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Buyer\Buyer;
use App\Models\Order\DescuentoDeLaVenta;
use App\Models\Order\DireccionDeLaVenta;
use App\Models\Order\EntregaDeLaVenta;
use App\Models\Order\OrdersSales;
use App\Models\Order\OrdersSalesDetail;
use App\Models\Payment\Payment;
use App\Models\Product\ProductBusiness;
use App\Models\User\UserAddress;
use App\Support\PrecioDeLaLinea;
use App\Support\UnidadDeVenta;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// El pedido V3: venta, líneas en unidades del kardex, dirección, entrega, pago y reservas.
class ArmadoDelPedido
{
    public function __construct(
        private readonly ExistenciasDelPedido $existencias,
        private readonly EconomiaDelPedido $economia,
        private readonly CreditoDeTienda $credito,
    ) {}

    /**
     * @param  iterable<array<string, mixed>>  $lineas
     * @param  Collection<int, mixed>  $precios
     * @param  array<string, mixed>  $cifras
     * @param  Collection<int, ProductBusiness>  $surtido
     */
    public function guardar(
        Buyer $comprador,
        int $negocioId,
        ?UserAddress $direccion,
        int $metodoId,
        iterable $lineas,
        Collection $precios,
        array $cifras,
        bool $esProgramado,
        mixed $fechaDeEntrega,
        bool $esRecogida,
        mixed $horaDeRecogida,
        int $compradorUserId,
        ?float $conCuantoPaga,
        Collection $surtido,
        string $canal = 'app',
    ): OrdersSales {
        $venta = OrdersSales::create([
            'business_id' => $negocioId,
            'buyer_id' => $comprador->id,
            'created_by' => $compradorUserId,
            'channel' => $canal,
            'fulfillment_type' => $esRecogida ? 'pickup' : 'delivery',
            // ADR-006 §2: con pasarela nace escondido; en $0 no hay cobro que esperar y nace como cualquiera.
            'status' => in_array($metodoId, PagoEnLinea::CON_PASARELA, true) && (float) $cifras['total'] > 0
                ? 'draft' : 'pending',
            'delivery_fee' => round((float) $cifras['domicilio'], 2),
            'discount' => 0,
            'courier_fee' => round((float) $cifras['domiciliaryFee'], 2),
            'platform_fee' => round((float) $cifras['platformFee'], 2),
            'delivery_subsidy' => round((float) $cifras['rebajaDomicilio'], 2),
        ]);

        foreach ($lineas as $p) {
            $this->linea($venta, $p, $precios, $surtido);
        }

        // El subtotal es la suma de las líneas guardadas: el trigger lo exige igual al confirmar.
        $venta->subtotal = (string) DB::table('sale_items')->where('sale_id', $venta->id)->sum('line_total');
        $venta->discount = (string) $this->guardarDescuentos($venta, $cifras);
        $venta->save();

        if (! $esRecogida && $direccion !== null) {
            $this->copiarDireccion($venta, $direccion, $comprador);
        }

        $programada = $esProgramado ? $fechaDeEntrega : ($esRecogida ? $horaDeRecogida : null);
        $entrega = EntregaDeLaVenta::create([
            'sale_id' => $venta->id,
            'business_id' => $negocioId,
            'type' => $esRecogida ? 'pickup' : 'delivery',
            'status' => 'pending',
            'scheduled_at' => $programada ? Carbon::parse($programada) : null,
        ]);

        if ($esRecogida) {
            PinDeEntrega::emitir($entrega);
        }

        $venta->refresh();
        $this->dejarPagoPendiente($venta, $metodoId, $conCuantoPaga, $compradorUserId);
        $this->existencias->descontar($venta, $programada ? Carbon::parse($programada) : null);

        return $venta->fresh() ?? $venta;
    }

    /**
     * @param  array<string, mixed>  $p
     * @param  Collection<int, mixed>  $precios
     * @param  Collection<int, ProductBusiness>  $surtido
     */
    private function linea(OrdersSales $venta, array $p, Collection $precios, Collection $surtido): void
    {
        $oferta = $surtido[(int) $p['product_id']];
        $factor = $oferta->factorDeLaUnidad();
        $alPeso = UnidadDeVenta::esPeso($oferta->sale_unit);

        if ($alPeso) {
            [$unitario, $cantidad] = PrecioDeLaLinea::pactado(
                $this->economia->importeDeLinea($p, $precios, $surtido),
                round((float) $this->cantidadPedida($p, $precios) * $factor, 3),
            );
        } else {
            $cantidad = (float) $p['amount'];
            $unitario = PrecioDeLaLinea::unitario($this->economia->importeDeLinea($p, $precios, $surtido), $cantidad);
        }

        OrdersSalesDetail::create([
            'sale_id' => $venta->id,
            'business_id' => $venta->business_id,
            'business_product_id' => $oferta->id,
            'product_id' => $oferta->product_id,
            'product_name' => (string) ($oferta->product->name ?? 'Producto'),
            'product_sku' => $oferta->sku,
            'sale_unit' => $oferta->unidadEnLaV3(),
            'quantity' => $cantidad,
            'requested_quantity' => $alPeso ? $cantidad : null,
            'requested_by_unit' => $alPeso ? (($p['pedido_por'] ?? null) === 'valor' ? 'valor' : 'cantidad') : null,
            'unit_price' => $unitario,
            'unit_cost' => $oferta->getRawOriginal('unit_cost'),
        ]);
    }

    private function copiarDireccion(OrdersSales $venta, UserAddress $direccion, Buyer $comprador): void
    {
        $direccion->loadMissing('municipality', 'complex');
        $usuario = $comprador->user;

        DireccionDeLaVenta::create([
            'sale_id' => $venta->id,
            'user_address_id' => $direccion->id,
            'address_line' => trim(implode(', ', array_filter([$direccion->street, $direccion->address]))) ?: 'Sin dirección',
            'municipality_name' => $direccion->municipality?->name,
            'complex_name' => $direccion->complex?->name,
            'tower' => $direccion->tower,
            'apartment' => $direccion->apartment,
            'latitude' => $direccion->latitude,
            'longitude' => $direccion->longitude,
            'recipient_name' => $usuario?->name,
            'recipient_phone' => $usuario?->phone,
        ]);
    }

    // El descuento que ya calculó `EconomiaDelPedido`: una fila por cupón o promoción.
    /** @param array<string, mixed> $cifras */
    private function guardarDescuentos(OrdersSales $venta, array $cifras): float
    {
        $filas = [];

        $cupon = $cifras['cupon'];
        if ($cupon !== null && (float) $cifras['descuentoCupon'] > 0) {
            $filas[] = ['type' => 'coupon', 'coupon_id' => $cupon->id, 'amount' => (float) $cifras['descuentoCupon'],
                'funding_source' => $cupon->advertiser_id ? 'advertiser' : ($cupon->business_id ? 'business' : 'platform'),
                'advertiser_id' => $cupon->advertiser_id ?: null, 'texto' => null];
        }

        foreach ($cifras['promociones'] ?? [] as $promo) {
            $filas[] = ['type' => 'promotion', 'promotion_id' => (int) $promo['promotion_id'],
                'amount' => (float) $promo['ahorro'], 'funding_source' => 'business', 'texto' => $promo['texto'] ?? null];
        }

        // Cupón y promoción juntos no pasan del subtotal: la última fila se recorta al tope ya calculado.
        $queda = round((float) $cifras['descuento'], 2);
        $total = 0.0;
        foreach ($filas as $fila) {
            $fila['amount'] = round(min((float) $fila['amount'], $queda), 2);
            if ($fila['amount'] <= 0) {
                continue;
            }
            $queda = round($queda - $fila['amount'], 2);
            $total += $fila['amount'];
            $this->apuntarDescuento($venta, $fila);
        }

        return round($total, 2);
    }

    // El tope lo cierra `guard_sale_discount` con la fila bloqueada: quien llega tarde recibe un 422.
    /** @param array<string, mixed> $fila */
    private function apuntarDescuento(OrdersSales $venta, array $fila): void
    {
        $texto = trim((string) Arr::pull($fila, 'texto'));

        try {
            DescuentoDeLaVenta::create($fila + ['sale_id' => $venta->id, 'business_id' => $venta->business_id]);
        } catch (QueryException $e) {
            if ($e->getCode() !== '23514') {
                throw $e;
            }

            throw new RuntimeException(match (true) {
                $fila['type'] === 'coupon' => 'Este cupón ya alcanzó su número máximo de usos o ya no está vigente.',
                $texto !== '' => "La promoción «{$texto}» se acaba de agotar. Vuelve al carrito para ver el precio sin ella.",
                default => 'Una de las promociones de tu pedido se acaba de agotar. Vuelve al carrito para ver el precio sin ella.',
            }, 0, $e);
        }
    }

    // ADR-005: el medio vive en `payments`. La pasarela abre su pago aparte; el fiado nace cobrado.
    private function dejarPagoPendiente(OrdersSales $venta, int $metodoId, ?float $conCuantoPaga, int $compradorUserId): void
    {
        $total = (float) $venta->total;

        if ($total <= 0 || in_array($metodoId, PagoEnLinea::CON_PASARELA, true)) {
            return;
        }

        if ($metodoId === CreditoDeTienda::METODO) {
            $this->credito->cobrar($venta, $compradorUserId);

            return;
        }

        Payment::create([
            'sale_id' => $venta->id,
            'business_id' => $venta->business_id,
            'payment_method_id' => $metodoId,
            'amount' => $total,
            'currency' => $venta->currency ?? 'COP',
            'status' => 'pending',
            'idempotency_key' => 'pedido:'.$venta->id,
            'cash_tendered' => in_array($metodoId, PagoEnLinea::CONTRA_ENTREGA, true)
                && $conCuantoPaga !== null && $conCuantoPaga >= $total ? $conCuantoPaga : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $linea
     * @param  Collection<int, mixed>  $precios
     */
    private function cantidadPedida(array $linea, Collection $precios): float
    {
        if (($linea['pedido_por'] ?? null) === 'valor') {
            $precio = (float) ($precios[$linea['product_id']] ?? 0);

            return $precio > 0 ? ((float) ($linea['requested_value'] ?? 0)) / $precio : 0.0;
        }

        return (float) ($linea['requested_qty'] ?? 0);
    }

    public static function aLaHoraLocal(mixed $fecha): ?string
    {
        if (! $fecha) {
            return null;
        }

        return Carbon::parse($fecha)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }
}
