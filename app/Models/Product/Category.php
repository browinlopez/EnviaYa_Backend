<?php

declare(strict_types=1);

namespace App\Models\Product;

use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property int $status
 * @property int|null $business_category_id
 * @property-read int $category_id
 * @property int $state
 */
class Category extends Audit
{
    use HasFactory;
    use NombresDeAntes;

    protected $table = 'categories';

    public $timestamps = false;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'category_id' => ['id', 'int'],
        'state' => ['status', 'int'],
    ];

    protected $fillable = [
        'name',
        'description',
        'state',
        'status',
        'business_category_id',
    ];

    /** @param Builder<Category> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', 1);
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'category_id');
    }

    // El vínculo de muchos a muchos con los tipos de negocio: «Bebidas» sirve a tiendas y restaurantes.
    /** @return list<int> */
    public static function idsDelTipo(int $tipo): array
    {
        return DB::table('category_business_categories')
            ->where('business_category_id', $tipo)
            ->pluck('category_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
