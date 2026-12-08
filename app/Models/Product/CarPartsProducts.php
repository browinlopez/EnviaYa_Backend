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
 * @property string|null $posicion
 * @property string|null $condicion
 */
class CarPartsProducts extends Audit
{
    use NombresDeAntes;

    protected $table = 'car_parts_products';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'car_part_product_id' => ['id', 'int'],
        'products_id' => ['product_id', 'int'],
        'posicion' => ['position', null],
        'condicion' => ['condition', null],
    ];

    protected $fillable = [
        'product_id',
        'products_id',
        'brand',
        'model',
        'year',
        'oem_code',
        'compatibility',
        'posicion',
        'condicion',
    ];

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
