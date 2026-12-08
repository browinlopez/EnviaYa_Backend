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
 * @property string|null $registro_invima
 * @property bool $requiere_formula
 */
class PharmacyProduct extends Audit
{
    use NombresDeAntes;

    protected $table = 'pharmacy_products';

    public $timestamps = false;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'pharmacy_product_id' => ['id', 'int'],
        'products_id' => ['product_id', 'int'],
        'registro_invima' => ['invima_registration', null],
        'requiere_formula' => ['requires_prescription', 'boolean'],
    ];

    // `expiration_date` queda sin uso: el vencimiento es del lote de cada tienda (ADR-004 §4).
    protected $fillable = [
        'product_id',
        'products_id',
        'active_ingredient',
        'dosage',
        'content',
        'presentation',
        'registro_invima',
        'requiere_formula',
        'expiration_date',
    ];

    protected $casts = ['requires_prescription' => 'boolean'];

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
