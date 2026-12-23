<?php

declare(strict_types=1);

namespace App\Models\Product;

use App\Models\Audit\Audit;
use App\Models\Business;
use App\Models\Concerns\OfertaComoAntes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

// Lo que una tienda ofrece de un producto; el saldo no vive aquí sino en el kardex (ADR-004 §2).
/**
 * @property int $id
 * @property int $business_id
 * @property int $product_id
 * @property int|null $category_id
 * @property string|null $display_unit
 * @property bool $allows_value_based_sale
 * @property bool $is_active
 * @property string $currency
 * @property string|null $sku
 * @property-read int $busines_products_id
 * @property-read int $busines_id
 * @property-read int $products_id
 * @property-read string $price
 * @property-read string $sale_unit
 * @property-read string|null $min_qty
 * @property-read string|null $step_qty
 * @property-read bool $por_valor
 * @property-read float|null $costo
 * @property-read int $amount
 * @property-read string $stock_weight
 * @property-read string|null $expiration_date
 * @property-read string $qualification
 * @property-read Product|null $product
 * @property-read Disponibilidad|null $disponibilidad
 * @property-read Lote|null $lote
 */
class ProductBusiness extends Audit
{
    use OfertaComoAntes;

    protected $table = 'business_products';

    public $timestamps = true;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'busines_products_id' => ['id', 'int'],
        'busines_id' => ['business_id', 'int'],
        'products_id' => ['product_id', 'int'],
        'por_valor' => ['allows_value_based_sale', 'boolean'],
    ];

    // Las columnas V3 se escriben ya traducidas (`CatalogoDeProductos::columnasDeLaOferta`).
    protected $fillable = [
        'business_id',
        'product_id',
        'category_id',
        'price',
        'sale_unit',
        'display_unit',
        'min_qty',
        'step_qty',
        'allows_value_based_sale',
        'unit_cost',
        'avg_cost',
        'qualification',
        'is_active',
    ];

    protected $casts = [
        'allows_value_based_sale' => 'boolean',
        'is_active' => 'boolean',
    ];

    // El saldo y el lote viajan con la oferta: sin ellos `amount` sería una consulta por fila.
    protected $with = ['disponibilidad', 'lote'];

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /** @return HasOne<Disponibilidad, $this> */
    public function disponibilidad(): HasOne
    {
        return $this->hasOne(Disponibilidad::class, 'business_product_id');
    }

    /** @return HasOne<Lote, $this> */
    public function lote(): HasOne
    {
        return $this->hasOne(Lote::class, 'business_product_id');
    }

    public function getExpirationDateAttribute(): ?string
    {
        return $this->lote?->expiration_date?->toDateString();
    }

    protected function disponibleEnLaV3(): float
    {
        return (float) ($this->disponibilidad->sellable_available ?? 0);
    }

    // Lo que se congela en la línea vendida: el promedio de las compras o, sin él, el de referencia.
    public function costoDeLaVenta(): ?string
    {
        $promedio = $this->getRawOriginal('avg_cost');

        return $promedio !== null ? (string) $promedio : $this->getRawOriginal('unit_cost');
    }

    // El dueño manda: el costo puesto a mano reinicia el promedio; las compras promedian desde ahí.
    /** @return array{avg_cost?: float|null} */
    public function promedioDesdeElCostoManual(?float $unitario): array
    {
        $antes = $this->getRawOriginal('unit_cost');
        $igual = $antes === null ? $unitario === null : $unitario !== null && round((float) $antes, 4) === round($unitario, 4);

        // El panel reenvía el costo al guardar el precio: si no cambió, el promedio de las compras sigue.
        return $this->exists && $igual ? [] : ['avg_cost' => $unitario];
    }
}
