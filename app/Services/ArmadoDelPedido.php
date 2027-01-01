<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Buyer\Buyer;
use App\Models\Order\DireccionDeLaVenta;
use App\Models\Order\EntregaDeLaVenta;
use App\Models\Order\OrdersSales;
use App\Models\Order\OrdersSalesDetail;
use App\Models\Payment\Payment;
use App\Models\Product\ProductBusiness;
use App\Models\User\UserAddress;
use App\Services\Devoluciones\SaldoAFavor;
use App\Support\Pesos;
use App\Support\PrecioDeLaLinea;
use App\Support\UnidadDeVenta;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// El pedido V3: venta, líneas en unidades del kardex, dirección, entrega, pago y reservas.
class ArmadoDelPedido
{
    public function __construct(
        private readonly ExistenciasDelPedido $existencias,
        private readonly EconomiaDelPedido $economia,
        private readonly CreditoDeTienda $credito,
        private readonly DescuentosDeLaVenta $descuentos,
        private readonly BonoDeBienvenida $bienvenida,
        private readonly ComisionDelConjunto $conjunto,
        private readonly SaldoAFavor $saldo,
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
        float $conSaldo = 0.0,
        bool $deEmpleado = false,
    ): OrdersSales {
        // Congela la comisión del conjunto si está activa; el conjunto se guarda siempre, para reportes.
        $comision = $this->conjunto->para($direccion?->complex_id, (float) $cifras['tarifaBase']);

        $venta = OrdersSales::create([
            'business_id' => $negocioId,
            'complex_id' => $direccion->complex_id ?? $comision['complex_id'],
            'complex_fee' => $comision['fee'],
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
            'same_complex_delivery' => (bool) ($cifras['mismoConjunto'] ?? false),
            'is_employee_purchase' => $deEmpleado,
        ]);

        foreach ($lineas as $p) {
            $this->linea($venta, $p, $precios, $surtido);
        }

        // El subtotal es la suma de las líneas guardadas: el trigger lo exige igual al confirmar.
        $venta->subtotal = (string) DB::table('sale_items')->where('sale_id', $venta->id)->sum('line_total');
        $venta->discount = (string) $this->descuentos->guardar($venta, $cifras);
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
        $usado = $conSaldo > 0 ? $this->saldo->usar($venta, $compradorUserId, $conSaldo) : 0.0;
        $this->dejarPagoPendiente($venta, $metodoId, $conCuantoPaga, $compradorUserId, $usado);
        $this->existencias->descontar($venta, $programada ? Carbon::parse($programada) : null);

        // Otorga los domicilios gratis de la primera compra o gasta uno de la billetera.
        $this->bienvenida->registrar(
            $compradorUserId,
            (int) $venta->id,
            (bool) ($cifras['bonoPrimera'] ?? false),
            (bool) ($cifras['bonoConsumirCredito'] ?? false),
        );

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
        // Pesado en la preorden: va el peso real y se cobra lo pactado con el cliente.
        $pesado = $alPeso && isset($p['weighed_qty']) ? round((float) $p['weighed_qty'] * $factor, 3) : null;
        $pedida = round((float) $this->cantidadPedida($p, $precios) * $factor, 3);

        if ($alPeso) {
            [$unitario, $cantidad] = PrecioDeLaLinea::pactado(
                $this->economia->importeDeLinea($p, $precios, $surtido),
                $pesado ?? $pedida,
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
            'requested_quantity' => $alPeso ? ($pesado !== null && $pedida > 0 ? $pedida : $cantidad) : null,
            'requested_by_unit' => $alPeso ? (($p['pedido_por'] ?? null) === 'valor' ? 'valor' : 'cantidad') : null,
            'unit_price' => $unitario,
            'unit_cost' => $oferta->costoDeLaVenta(),
            'weighed_at' => $pesado !== null ? ($p['weighed_at'] ?? now()) : null,
            'weighed_by' => $pesado !== null ? ($p['weighed_by'] ?? null) : null,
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

    // ADR-005: el medio vive en `payments`. La pasarela abre su pago aparte; el fiado nace cobrado.
    private function dejarPagoPendiente(OrdersSales $venta, int $metodoId, ?float $conCuantoPaga, int $compradorUserId, float $conSaldo): void
    {
        // Lo que el saldo a favor ya pagó no se vuelve a cobrar: el otro medio cubre solo lo que falta.
        $total = round((float) $venta->total - $conSaldo, 2);

        if ($total <= 0 || in_array($metodoId, PagoEnLinea::CON_PASARELA, true)) {
            return;
        }

        if ($metodoId === CreditoDeTienda::METODO) {
            $this->credito->cobrar($venta, $compradorUserId, null, $conSaldo > 0 ? $total : null);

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
            'cash_tendered' => $metodoId === 1 && $conCuantoPaga !== null && $conCuantoPaga >= $total ? $conCuantoPaga : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $linea
     * @param  Collection<int, mixed>  $precios
     */
    private function cantidadPedida(array $linea, Collection $precios): float
    {
        // El peso sale de lo que se cobra, ya al 100: «$2.437 de queso» se pesa para $2.400.
        if (($linea['pedido_por'] ?? null) === 'valor') {
            $precio = (float) ($precios[$linea['product_id']] ?? 0);

            return $precio > 0 ? Pesos::alCien((float) ($linea['requested_value'] ?? 0)) / $precio : 0.0;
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
