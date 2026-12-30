<?php

declare(strict_types=1);

namespace App\Services\Devoluciones;

use App\Exceptions\DevolucionNoPermitida;
use App\Models\Order\OrdersSales;
use App\Models\Order\OrdersSalesDetail;
use App\Models\Payment\Payment;
use App\Models\Product\ProductBusiness;
use App\Services\Inventario\InventarioV3;
use App\Services\Ventas\CajaAutomatica;
use App\Support\Pesos;
use App\Support\PrecioDeLaLinea;
use App\Support\UnidadDeVenta;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// El huevo roto del cartón: lo mismo nuevo sin plata, o devolverlo, o cambiarlo por otro producto.
class CambioPorDanado
{
    public const MISMO = 'mismo';

    public const DEVOLVER = 'devolver';

    public const OTRO = 'otro';

    public function __construct(
        private readonly CuentaDeLaDevolucion $cuenta,
        private readonly RegistroDeLaDevolucion $registro,
        private readonly DevolucionDelMostrador $mostrador,
        private readonly DevolucionDeUnPedido $pedidos,
        private readonly InventarioV3 $inventario,
        private readonly CajaAutomatica $caja,
    ) {}

    /**
     * @param  array{destino?: string|null, products_id?: int|null, cantidad_nueva?: float|null, nota?: string|null}  $extra
     * @return array<string, mixed>
     */
    public function cambiar(OrdersSales $venta, int $lineaId, float $cantidad, string $modo, array $extra, int $quien): array
    {
        $esPedido = in_array($venta->channel, OrdersSales::CANALES_DE_PEDIDO, true);

        if ($venta->status !== 'completed') {
            throw new DevolucionNoPermitida($esPedido ? 'Solo se cambia lo de un pedido ya entregado.' : 'Solo se cambia lo de una venta ya cobrada.');
        }

        app(MismoDia::class)->exigir($venta);

        // Llega en lo que ve el tendero (libras, unidades); la V3 guarda gramos.
        $cantidad = round($cantidad * (int) ($this->cuenta->lineas((int) $venta->id)->get($lineaId)->factor ?? 1), 3);
        $nota = $extra['nota'] ?? null;

        return match ($modo) {
            self::MISMO => DB::transaction(fn () => $this->elMismo($venta, $lineaId, $cantidad, $nota, $quien)),
            self::DEVOLVER => $this->devolver($venta, $lineaId, $cantidad, $extra['destino'] ?? null, $nota, $quien, $esPedido),
            self::OTRO => $this->porOtro($venta, $lineaId, $cantidad, $extra, $quien, $esPedido),
            default => throw new DevolucionNoPermitida('El cambio es por el mismo producto, por otro o devolviéndolo.'),
        };
    }

    /** @return array<string, mixed> */
    private function elMismo(OrdersSales $venta, int $lineaId, float $cantidad, ?string $nota, int $quien): array
    {
        $venta = OrdersSales::whereKey($venta->id)->lockForUpdate()->firstOrFail();
        $linea = $this->linea($venta, $lineaId, $cantidad);
        $oferta = ProductBusiness::findOrFail((int) $linea->business_product_id);
        // Lo dañado sale como merma «dano»; el nuevo es el que sale del estante: una sola salida.
        $movimiento = $this->inventario->registrar($oferta, 'waste', -$cantidad, 'cambio:'.Str::uuid(), $quien,
            'Cambio por dañado de la venta #'.$venta->id, 'dano', $linea->unit_cost !== null ? (float) $linea->unit_cost : null);
        $costo = round((float) ($linea->unit_cost ?? 0) * $cantidad, 2);

        $id = $this->anotar($venta, $linea, $cantidad, self::MISMO, $nota, $quien, ['inventory_movement_id' => $movimiento['id'], 'damaged_cost' => $costo]);

        return $this->forma($id, $venta, $linea, $cantidad, self::MISMO, null, null, 0.0,
            'Entrégale '.$this->cantidad($cantidad).' de «'.$linea->product_name.'» nuevo. No se mueve plata.');
    }

    /** @return array<string, mixed> */
    private function devolver(OrdersSales $venta, int $lineaId, float $cantidad, ?string $destino, ?string $nota, int $quien, bool $esPedido): array
    {
        $destino ??= $esPedido ? $this->pedidos->porDefecto($venta) : $this->mostrador->porDefecto($venta);
        $permitidos = $esPedido ? $this->pedidos->destinos($venta) : $this->mostrador->destinos($venta);

        if (! in_array($destino, $permitidos, true)) {
            throw new DevolucionNoPermitida('Ese destino de la plata no aplica para esta venta.');
        }

        [$hecho, $id] = DB::transaction(function () use ($venta, $lineaId, $cantidad, $destino, $nota, $quien) {
            $linea = $this->linea($venta, $lineaId, $cantidad);
            $hecho = $this->registro->registrar($venta, [['linea_id' => $lineaId, 'cantidad' => $cantidad / $linea->factor, 'al_estante' => 0]],
                $destino, 'danado', $nota, $quien);

            return [$hecho, $this->anotar($venta, $linea, $cantidad, self::DEVOLVER, $nota, $quien,
                ['return_id' => $hecho['id'], 'damaged_cost' => $hecho['plan']['costo_danado']])];
        });

        $devolucion = $esPedido ? $this->pedidos->despues($venta, $hecho) : app(LoDevolvible::class)->respuesta($hecho, null);
        $linea = $this->cuenta->lineas((int) $venta->id)->get($lineaId);

        return $this->forma($id, $venta, $linea, $cantidad, self::DEVOLVER, $devolucion, null, -$hecho['monto'], $devolucion['texto']);
    }

    /**
     * @param  array{products_id?: int|null, cantidad_nueva?: float|null, nota?: string|null}  $extra
     * @return array<string, mixed>
     */
    private function porOtro(OrdersSales $venta, int $lineaId, float $cantidad, array $extra, int $quien, bool $esPedido): array
    {
        $oferta = ProductBusiness::where('business_id', $venta->business_id)->where('product_id', (int) ($extra['products_id'] ?? 0))->first()
            ?? throw new DevolucionNoPermitida('Ese producto no está en tu tienda.');

        if (UnidadDeVenta::esPeso($oferta->sale_unit)) {
            throw new DevolucionNoPermitida('Por ahora el cambio es por un producto que se vende por unidades.');
        }

        $nuevas = (float) ($extra['cantidad_nueva'] ?? 1);
        $precio = (float) Pesos::linea((float) $oferta->price, $nuevas);

        if ($precio < 100) {
            throw new DevolucionNoPermitida('Ese producto no tiene precio. Ponle precio antes de cambiarlo.');
        }

        // La diferencia se arregla en la caja: sale lo devuelto y entra la venta nueva.
        [$hecho, $id, $nueva, $linea] = DB::transaction(function () use ($venta, $lineaId, $cantidad, $extra, $quien, $oferta, $nuevas, $precio) {
            $linea = $this->linea($venta, $lineaId, $cantidad);
            $hecho = $this->registro->registrar($venta, [['linea_id' => $lineaId, 'cantidad' => $cantidad / $linea->factor, 'al_estante' => 0]],
                RegistroDeLaDevolucion::EFECTIVO, 'danado', $extra['nota'] ?? null, $quien);
            $nueva = $this->venderReemplazo($venta, $oferta, $nuevas, $precio, $quien);
            $id = $this->anotar($venta, $linea, $cantidad, self::OTRO, $extra['nota'] ?? null, $quien, [
                'return_id' => $hecho['id'], 'new_sale_id' => $nueva, 'difference' => round($precio - $hecho['monto'], 2),
                'damaged_cost' => $hecho['plan']['costo_danado'],
            ]);

            return [$hecho, $id, $nueva, $linea];
        });

        $diferencia = round($precio - $hecho['monto'], 2);
        $texto = match (true) {
            $diferencia > 0 => 'Cóbrale '.Pesos::texto($diferencia).' de diferencia.',
            $diferencia < 0 => 'Devuélvele '.Pesos::texto(-$diferencia).' de diferencia.',
            default => 'Quedan a paz y salvo: no hay diferencia.',
        };
        $devolucion = app(LoDevolvible::class)->respuesta($hecho, null);

        return $this->forma($id, $venta, $linea, $cantidad, self::OTRO, $devolucion, $nueva, $diferencia, $texto);
    }

    // Una venta del Mostrador por el producto nuevo, en efectivo y a precio de lista.
    private function venderReemplazo(OrdersSales $venta, ProductBusiness $oferta, float $cantidad, float $precio, int $quien): int
    {
        $negocio = (int) $venta->business_id;
        $nueva = OrdersSales::create([
            'business_id' => $negocio, 'buyer_id' => $venta->buyer_id, 'created_by' => $quien, 'channel' => 'pos',
            'fulfillment_type' => 'immediate', 'status' => 'pending', 'cash_register_session_id' => $this->caja->turno($negocio, $quien),
        ]);
        $renglon = OrdersSalesDetail::create([
            'sale_id' => $nueva->id, 'business_id' => $negocio, 'business_product_id' => $oferta->id,
            'product_id' => (int) $oferta->product_id, 'product_name' => (string) ($oferta->product->name ?? 'Producto'),
            'sale_unit' => $oferta->unidadEnLaV3(), 'quantity' => $cantidad,
            'unit_price' => PrecioDeLaLinea::unitario($precio, $cantidad), 'unit_cost' => $oferta->costoDeLaVenta(),
        ]);
        $nueva->forceFill(['subtotal' => (string) DB::table('sale_items')->where('sale_id', $nueva->id)->sum('line_total')])->save();
        $nueva->forceFill(['status' => 'confirmed', 'confirmed_at' => now()])->save();
        $this->inventario->venderEnMostrador((int) $renglon->id, $quien);
        $total = (float) $nueva->refresh()->total;

        $pago = Payment::create([
            'sale_id' => $nueva->id, 'business_id' => $negocio, 'payment_method_id' => 1, 'amount' => $total,
            'currency' => $nueva->currency, 'status' => 'succeeded', 'paid_at' => now(), 'idempotency_key' => 'cambio:'.$nueva->id,
        ]);
        DB::table('cash_register_movements')->insert([
            'cash_register_session_id' => $nueva->cash_register_session_id, 'business_id' => $negocio, 'payment_id' => $pago->id,
            'movement_type' => 'sale', 'amount_delta' => $total, 'event_key' => 'venta:'.$nueva->id, 'created_by' => $quien,
            'created_at' => now(),
        ]);
        $nueva->forceFill(['status' => 'completed', 'completed_at' => now()])->save();

        return (int) $nueva->id;
    }

    private function linea(OrdersSales $venta, int $lineaId, float $cantidad): object
    {
        $linea = $this->cuenta->lineas((int) $venta->id)->get($lineaId) ?? throw new DevolucionNoPermitida('Ese producto no es de esta venta.');

        if ($cantidad <= 0 || $cantidad > (float) $linea->devolvible + 0.0005) {
            throw new DevolucionNoPermitida('De «'.$linea->product_name.'» solo se pueden cambiar '
                .CuentaDeLaDevolucion::enLoQueVende((float) $linea->devolvible, $linea).'.');
        }

        return $linea;
    }

    /** @param array<string, mixed> $extra */
    private function anotar(OrdersSales $venta, object $linea, float $cantidad, string $modo, ?string $nota, int $quien, array $extra): int
    {
        return (int) DB::table('sale_exchanges')->insertGetId($extra + [
            'business_id' => $venta->business_id, 'sale_id' => $venta->id, 'sale_item_id' => $linea->id,
            'quantity' => $cantidad, 'mode' => $modo, 'notes' => $nota !== null ? mb_substr($nota, 0, 300) : null,
            'created_by' => $quien,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $devolucion
     * @return array<string, mixed>
     */
    private function forma(int $id, OrdersSales $venta, object $linea, float $cantidad, string $modo, ?array $devolucion, ?int $nueva, float $diferencia, string $texto): array
    {
        return [
            'cambio_id' => $id,
            'modo' => $modo,
            'venta_id' => (int) $venta->id,
            'linea_id' => (int) $linea->id,
            'nombre' => (string) $linea->product_name,
            'cantidad' => $cantidad,
            'devolucion' => $devolucion,
            'venta_nueva_id' => $nueva,
            // Positivo: la tienda cobra la diferencia; negativo: la devuelve.
            'diferencia' => $diferencia,
            'texto' => $texto,
        ];
    }

    private function cantidad(float $cantidad): string
    {
        return rtrim(rtrim(number_format($cantidad, 3, ',', '.'), '0'), ',');
    }
}
