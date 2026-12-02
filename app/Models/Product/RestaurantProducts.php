<?php

declare(strict_types=1);

namespace App\Models\Product;

use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $product_id
 * @property-read int $products_id
 * @property int|null $minutos_preparacion
 * @property string|null $acompanamientos
 * @property bool $es_vegetariano
 */
class RestaurantProducts extends Audit
{
    use NombresDeAntes;

    protected $table = 'restaurant_products';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'restaurant_product_id' => ['id', 'int'],
        'products_id' => ['product_id', 'int'],
        'minutos_preparacion' => ['preparation_minutes', 'int'],
        'acompanamientos' => ['side_dishes', null],
        'es_vegetariano' => ['is_vegetarian', 'boolean'],
    ];

    protected $fillable = [
        'product_id',
        'products_id',
        'food_type',
        'portion_size',
        'is_vegan',
        'is_gluten_free',
        'allergens',
        'minutos_preparacion',
        'acompanamientos',
        'es_vegetariano',
    ];

    protected $casts = [
        'is_vegan' => 'boolean',
        'is_gluten_free' => 'boolean',
        'is_vegetarian' => 'boolean',
        'preparation_minutes' => 'integer',
    ];

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
