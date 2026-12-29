<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Chat\LineaDePreorden;
use App\Models\Chat\Preorden;
use App\Support\Pesos;
use App\Support\UnidadDeVenta;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * LA CUENTA DE UNA PREORDEN: una sola, para la tarjeta, la cotización y el cobro.
 *
 * Antes la tarjeta del chat sacaba su descuento por su cuenta y el cobro por la
 * suya. La tarjeta no sabía que un producto se vende al peso y le aplicaba la
 * promoción; el pago sí lo sabía y no. Resultado: la tarjeta decía $17.680 y el
 * pedido salió por $20.940 (otro descuento y, encima, el domicilio).
 *
 * Ahora las líneas que se cobran salen de `preorder_items` y del surtido, no de
 * lo que mande la app, y las cifras de `EconomiaDelPedido::calcular`, el mismo
 * cálculo del carrito: promociones, bono de bienvenida, cupón y domicilio.
 */
class CuentaDeLaPreorden
{
    public function __construct(private readonly EconomiaDelPedido $economia) {}

    // Las líneas de la preorden tal como las cobra el pedido.
    /**
     * @param  Collection<int, mixed>  $surtido  producto => fila de business_products
     * @return list<array{product_id:int,amount:int,pedido_por:?string,requested_qty:?float,requested_value:?float,weighed_qty:?float,weighed_at:mixed,weighed_by:?int}>
     */
    public function lineas(Preorden $fila, Collection $surtido): array
    {
        return $fila->lineas->filter(fn (LineaDePreorden $l) => $l->product_id !== null)
            ->map(function (LineaDePreorden $l) use ($surtido) {
                $id = (int) $l->product_id;
                $cantidad = (float) $l->quantity;
                $alPeso = UnidadDeVenta::esPeso($surtido[$id]->sale_unit ?? UnidadDeVenta::UNIDAD);
                $vieja = self::sinComoSePidio($l, $surtido);
                // Sin cómo se pidió, 1 × $35.000 de queso era la plata pactada, no 1 libra: va por valor.
                $como = $l->requested_by_unit ?? ($alPeso ? 'valor' : null);

                return [
                    'product_id' => $id,
                    // `amount` cuenta toques: al peso es 1 por línea, como lo manda la app.
                    'amount' => max(1, (int) ceil($cantidad)),
                    'pedido_por' => $alPeso ? $como : null,
                    'requested_qty' => $alPeso && $como === 'cantidad' ? $cantidad : null,
                    'requested_value' => $alPeso && $como === 'valor'
                        ? ($vieja ? (float) Pesos::linea((float) $l->unit_price, $cantidad) : (float) $l->agreed_amount)
                        : null,
                    // Lo que la tienda pesó en la preorden: el pedido nace pesado y no se vuelve a pesar.
                    'weighed_qty' => $alPeso && $l->weighed_qty !== null ? (float) $l->weighed_qty : null,
                    'weighed_at' => $alPeso && $l->weighed_qty !== null ? $l->weighed_at : null,
                    'weighed_by' => $alPeso && $l->weighed_qty !== null ? $l->weighed_by : null,
                ];
            })->values()->all();
    }

    // La armaba «Armarle el pedido» del panel: al peso, con toques y precio a mano, sin peso ni plata.
    /** @param  Collection<int, mixed>  $surtido */
    public static function sinComoSePidio(LineaDePreorden $l, Collection $surtido): bool
    {
        $oferta = $surtido[(int) $l->product_id] ?? null;

        return $l->requested_by_unit === null && UnidadDeVenta::esPeso($oferta->sale_unit ?? UnidadDeVenta::UNIDAD);
    }

    // Cotiza la preorden contra el surtido y las reglas de hoy; `$entrega` es null con recogida.
    /**
     * @param  array{0: ?float, 1: ?float, 2?: ?int}|null  $entrega
     * @return array{lineas: list<array<string, mixed>>, precios: Collection<int, mixed>, surtido: Collection<int, mixed>, faltantes: Collection<int, mixed>, cifras: array<string, mixed>}
     */
    public function cotizar(
        Preorden $fila,
        bool $esRecogida,
        ?array $entrega = null,
        ?string $codigoCupon = null,
    ): array {
        $negocioId = (int) $fila->business_id;
        $ids = $fila->lineas->pluck('product_id')->filter()->map(fn ($id) => ['product_id' => (int) $id])->all();
        [$deLista, $faltantes, $surtido] = $this->economia->preciosDelServidor($ids, $negocioId);
        $lineas = array_values(array_filter($this->lineas($fila, $surtido), fn ($l) => $deLista->has($l['product_id'])));

        // El precio pactado es el de `preorder_items`; si no es el de lista, ya es la rebaja y no lleva promoción.
        $precios = clone $deLista;
        $aMano = [];
        foreach ($fila->lineas as $l) {
            $id = (int) $l->product_id;
            $precio = round((float) $l->unit_price, 2);
            if ($precio <= 0 || ! $deLista->has($id)) {
                continue;
            }
            // El peso a despachar sale de la plata entre el precio del catálogo; la plata ya es lo pactado.
            if (self::sinComoSePidio($l, $surtido)) {
                $aMano[] = $id;

                continue;
            }
            if ($precio !== round((float) $deLista[$id], 2)) {
                $aMano[] = $id;
            }
            $precios->put($id, $precio);
        }

        $negocio = DB::table('businesses')->where('id', $negocioId)->first(['latitude', 'longitude']);
        $cifras = $this->economia->calcular(
            $lineas,
            $precios,
            $codigoCupon,
            (int) $fila->buyer_user_id,
            $negocioId,
            $esRecogida,
            $negocio?->latitude !== null ? (float) $negocio->latitude : null,
            $negocio?->longitude !== null ? (float) $negocio->longitude : null,
            $entrega[0] ?? null,
            $entrega[1] ?? null,
            $surtido,
            array_values(array_unique($aMano)),
            isset($entrega[2]) ? (int) $entrega[2] : null,
        );

        return compact('lineas', 'precios', 'surtido', 'faltantes', 'cifras');
    }

    /**
     * Lo que pinta la tarjeta antes de pagar: la cotización con la dirección de siempre del cliente.
     *
     * @return array<string, mixed>
     */
    public function paraLaTarjeta(Preorden $fila): array
    {
        $direccion = $this->direccionDeSiempre((int) $fila->buyer_user_id);
        $cifras = $this->cotizar(
            $fila,
            $direccion === null,
            $direccion === null ? null : [
                $direccion->latitude !== null ? (float) $direccion->latitude : null,
                $direccion->longitude !== null ? (float) $direccion->longitude : null,
                $direccion->complex_id !== null ? (int) $direccion->complex_id : null,
            ],
        )['cifras'];

        return self::desglose($cifras, $direccion === null ? null : (int) $direccion->id);
    }

    /**
     * El desglose que guarda la tarjeta (`cuenta`): mismas claves que la cotización de la app.
     *
     * @param  array<string, mixed>  $cifras
     * @return array<string, mixed>
     */
    public static function desglose(array $cifras, ?int $direccionId): array
    {
        $subtotal = round((float) $cifras['subtotal'], 2);
        $descuento = round((float) $cifras['descuento'], 2);

        return [
            'subtotal' => $subtotal,
            'descuento' => $descuento,
            'descuento_promo' => round((float) ($cifras['descuentoPromo'] ?? 0), 2),
            'descuento_bienvenida' => round((float) ($cifras['descuentoBienvenida'] ?? 0), 2),
            'descuento_cupon' => round((float) ($cifras['descuentoCupon'] ?? 0), 2),
            'promociones' => array_values(array_map(fn ($p) => [
                'promotion_id' => (int) $p['promotion_id'], 'texto' => (string) $p['texto'], 'ahorro' => (float) $p['ahorro'],
            ], $cifras['promociones'] ?? [])),
            'total_productos' => round($subtotal - $descuento, 2),
            'domicilio' => round((float) $cifras['domicilio'], 2),
            'total' => round((float) $cifras['total'], 2),
            // La dirección con que se calculó el domicilio; null es recoger en la tienda.
            'address_id' => $direccionId,
        ];
    }

    /**
     * El desglose de una preorden ya pagada: lo congelado en la venta, no una cotización nueva.
     *
     * @return array<string, mixed>|null
     */
    public function delPedido(int $ventaId): ?array
    {
        $venta = DB::table('sales')->where('id', $ventaId)->first(['subtotal', 'discount', 'delivery_fee', 'total']);

        if ($venta === null) {
            return null;
        }

        $porTipo = DB::table('sale_discounts')->where('sale_id', $ventaId)
            ->selectRaw('type, sum(amount) as monto')->groupBy('type')->pluck('monto', 'type');
        $direccion = DB::table('sale_addresses')->where('sale_id', $ventaId)->value('user_address_id');

        return [
            'subtotal' => round((float) $venta->subtotal, 2),
            'descuento' => round((float) $venta->discount, 2),
            'descuento_promo' => round((float) ($porTipo['promotion'] ?? 0), 2),
            'descuento_bienvenida' => round((float) ($porTipo['welcome'] ?? 0), 2),
            'descuento_cupon' => round((float) ($porTipo['coupon'] ?? 0), 2),
            'promociones' => [],
            'total_productos' => round((float) $venta->subtotal - (float) $venta->discount, 2),
            'domicilio' => round((float) $venta->delivery_fee, 2),
            'total' => round((float) $venta->total, 2),
            'address_id' => $direccion !== null ? (int) $direccion : null,
        ];
    }

    // La última dirección con que pidió; si nunca pidió, la última que guardó.
    private function direccionDeSiempre(int $userId): ?object
    {
        $usada = DB::table('sale_addresses')
            ->join('sales', 'sales.id', '=', 'sale_addresses.sale_id')
            ->join('buyers', 'buyers.id', '=', 'sales.buyer_id')
            ->where('buyers.user_id', $userId)
            ->whereNotNull('sale_addresses.user_address_id')
            ->orderByDesc('sales.id')
            ->value('sale_addresses.user_address_id');

        $activas = DB::table('user_addresses')->where('user_id', $userId)->where('status', 1);

        return ($usada !== null ? (clone $activas)->where('id', $usada)->first() : null)
            ?? $activas->orderByDesc('id')->first();
    }
}
