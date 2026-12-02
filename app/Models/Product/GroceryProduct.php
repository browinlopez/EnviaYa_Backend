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
 */
class GroceryProduct extends Audit
{
    use NombresDeAntes;

    protected $table = 'grocery_products';

    public $timestamps = false;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'grocery_product_id' => ['id', 'int'],
        'products_id' => ['product_id', 'int'],
    ];

    protected $fillable = ['product_id', 'products_id', 'brand', 'size', 'expiration_date'];

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
