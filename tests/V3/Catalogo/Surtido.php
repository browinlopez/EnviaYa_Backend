<?php

declare(strict_types=1);

namespace Tests\V3\Catalogo;

use App\Models\Business;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Product\ProductBusiness;
use App\Services\CatalogoDeProductos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\V3\Identidad\Personas;

// Productos, ofertas y ventas V3 armados por los servicios, como la app; todo se deshace al final.
final class Surtido
{
    public static function categoria(string $nombre = 'Abarrotes V3', int $tipo = 1): Category
    {
        $categoria = Category::create(['name' => $nombre.' '.Str::random(4), 'state' => 1, 'business_category_id' => $tipo]);
        DB::table('category_business_categories')->insert(['category_id' => $categoria->id, 'business_category_id' => $tipo]);

        return $categoria;
    }

    /** @param array<string, mixed> $datos */
    public static function producto(array $datos = []): Product
    {
        return app(CatalogoDeProductos::class)->proponer($datos + [
            'name' => 'Producto V3 '.Str::random(6),
            'barcode' => '29'.random_int(10_000_000_000, 99_999_999_999),
        ], 'equipo');
    }

    /** @param array<string, mixed> $comoSeVende */
    public static function oferta(
        Business $negocio,
        float $precio = 3500,
        float $saldo = 0,
        array $comoSeVende = [],
        ?Product $producto = null,
        ?int $autor = null,
    ): ProductBusiness {
        $producto ??= self::producto();

        return app(CatalogoDeProductos::class)->agregarATienda(
            (int) $negocio->getKey(),
            (int) $producto->id,
            $precio,
            $saldo,
            $comoSeVende,
            $autor,
        );
    }

    /** @return object{on_hand: string, reserved: string} */
    public static function saldo(ProductBusiness $oferta): object
    {
        return DB::table('inventory_stocks')->where('business_product_id', $oferta->id)->first(['on_hand', 'reserved']);
    }

    /** @return list<object> */
    public static function movimientos(ProductBusiness $oferta): array
    {
        return DB::table('inventory_movements')->where('business_product_id', $oferta->id)->orderBy('id')
            ->get(['movement_type', 'quantity_delta', 'event_key', 'batch_id', 'created_by'])->all();
    }

    // Una venta por recoger con una línea, en unidades de la V3, como la armará el módulo 3.4.
    /** @return array{0: int, 1: int} [venta, línea] */
    public static function venta(ProductBusiness $oferta, float $cantidad): array
    {
        $comprador = (int) DB::table('buyers')->where('user_id', Personas::con(1)->getKey())->value('id');
        $precio = (float) $oferta->getRawOriginal('price');

        $venta = (int) DB::table('sales')->insertGetId([
            'business_id' => $oferta->business_id,
            'buyer_id' => $comprador,
            'channel' => 'app',
            'fulfillment_type' => 'pickup',
            'status' => 'pending',
            'subtotal' => round($cantidad * $precio, 2),
        ]);

        $linea = (int) DB::table('sale_items')->insertGetId([
            'sale_id' => $venta,
            'business_id' => $oferta->business_id,
            'business_product_id' => $oferta->id,
            'product_id' => $oferta->product_id,
            'product_name' => 'Línea V3',
            'sale_unit' => $oferta->unidadEnLaV3(),
            'quantity' => $cantidad,
            'unit_price' => $precio,
        ]);

        DB::table('sale_fulfillments')->insert([
            'sale_id' => $venta,
            'business_id' => $oferta->business_id,
            'type' => 'pickup',
        ]);

        return [$venta, $linea];
    }

    public static function confirmar(int $venta): void
    {
        DB::table('sales')->where('id', $venta)->update(['status' => 'confirmed', 'confirmed_at' => now()]);
    }
}
