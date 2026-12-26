<?php

declare(strict_types=1);

namespace App\Models\Product;

use App\Models\Concerns\OfertaComoAntes;
use Illuminate\Database\Eloquent\Relations\Pivot;

// El `pivot` de `Business::products()`: la oferta V3 con las claves de `products_business`.
/**
 * @property-read int $busines_products_id
 * @property-read int $busines_id
 * @property-read int $products_id
 * @property-read string|null $price
 * @property-read string $sale_unit
 * @property-read string|null $min_qty
 * @property-read string|null $step_qty
 * @property-read bool $por_valor
 * @property-read float|null $costo
 * @property-read int $amount
 * @property-read string $stock_weight
 * @property-read int|null $category_id
 * @property-read string|null $qualification
 */
class OfertaEnLaTienda extends Pivot
{
    use OfertaComoAntes;

    protected $table = 'business_products';

    // El `pivot` publicado es el de MySQL: sin la llave propia ni las columnas nuevas de la V3.
    protected $hidden = ['id', 'display_unit', 'unit_cost', 'is_active', 'disponible', 'min_stock'];

    protected $appends = ['amount', 'stock_weight', 'costo'];

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'busines_products_id' => ['id', 'int'],
        'busines_id' => ['business_id', 'int'],
        'products_id' => ['product_id', 'int'],
        'por_valor' => ['allows_value_based_sale', 'boolean'],
    ];

    protected function disponibleEnLaV3(): float
    {
        return (float) ($this->attributes['disponible'] ?? 0);
    }
}
