<?php

declare(strict_types=1);

namespace App\Models\Product;

use App\Models\Concerns\NombresDeAntes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// El producto como lo piensa quien compra; lo que se vende son sus variantes en `products`.
/**
 * @property int $id
 * @property string $name
 * @property string|null $brand
 * @property int|null $category_id
 * @property string|null $image
 * @property string|null $description
 * @property string $source
 * @property-read int $group_id
 * @property string $origen
 */
class ProductGroup extends Model
{
    use NombresDeAntes;

    protected $table = 'product_groups';

    public $timestamps = true;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = ['group_id' => ['id', 'int']];

    protected $fillable = ['name', 'brand', 'category_id', 'image', 'description', 'origen', 'source'];

    public function getOrigenAttribute(): ?string
    {
        $source = $this->attributes['source'] ?? null;
        $origen = array_search($source, Product::ORIGENES, true);

        return $origen === false ? $source : $origen;
    }

    public function setOrigenAttribute(?string $origen): void
    {
        $this->attributes['source'] = Product::ORIGENES[$origen] ?? ($origen ?? 'automatic');
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'group_id');
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    // La foto de cualquier variante sirve para la tarjeta: evita subir una más solo para el grupo.
    public function imagenParaMostrar(): ?string
    {
        if ($this->image) {
            return $this->image;
        }

        return $this->products->firstWhere(fn ($p) => ! empty($p->image))?->image;
    }
}
