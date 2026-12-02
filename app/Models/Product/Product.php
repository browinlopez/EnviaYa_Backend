<?php

declare(strict_types=1);

namespace App\Models\Product;

use App\Models\Audit\Audit;
use App\Models\Business;
use App\Models\Concerns\NombresDeAntes;
use App\Models\Order\OrdersSales;
use App\Models\Order\OrdersSalesDetail;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

// Anotado entero: Larastan no ve las columnas de la tabla V3 ni los alias de antes.
/**
 * @property int $id
 * @property string $name
 * @property string|null $barcode
 * @property string|null $variant
 * @property string|null $content
 * @property string|null $presentation
 * @property bool $requires_refrigeration
 * @property string|null $description
 * @property string|null $brand
 * @property int|null $category_id
 * @property string|null $image
 * @property int $status
 * @property string $source
 * @property int|null $owner_business_id
 * @property bool $is_in_global_catalog
 * @property Carbon|null $reviewed_at
 * @property int|null $group_id
 * @property-read int $products_id
 * @property int $state
 * @property string|null $variante
 * @property bool $requiere_frio
 * @property int|null $busines_id_propietario
 * @property int $en_catalogo_general
 * @property Carbon|null $revisado_at
 * @property string $origen
 * @property-read Category|null $category
 * @property-read ProductGroup|null $group
 * @property-read OfertaEnLaTienda $pivot
 */
class Product extends Audit
{
    use NombresDeAntes;

    protected $table = 'products';

    public $timestamps = true;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'products_id' => ['id', 'int'],
        'state' => ['status', 'int'],
        'variante' => ['variant', null],
        'requiere_frio' => ['requires_refrigeration', 'boolean'],
        'busines_id_propietario' => ['owner_business_id', 'int'],
        // MySQL lo guardaba como tinyint: el panel sigue leyendo 0/1.
        'en_catalogo_general' => ['is_in_global_catalog', 'bool'],
        'revisado_at' => ['reviewed_at', null],
    ];

    // `origen` decía el sitio de entrada en español; la V3 lo guarda en inglés en `source`.
    public const ORIGENES = [
        'tendero' => 'business',
        'equipo' => 'staff',
        'automatico' => 'automatic',
        'excel' => 'import',
        'migracion' => 'migration',
    ];

    protected $fillable = [
        'name', 'barcode', 'description', 'brand', 'category_id', 'image',
        'state', 'status', 'origen', 'source',
        'group_id', 'variante', 'variant',
        'content', 'presentation', 'requiere_frio', 'requires_refrigeration',
        'busines_id_propietario', 'owner_business_id',
        'en_catalogo_general', 'is_in_global_catalog',
        'revisado_at', 'reviewed_at',
    ];

    protected $casts = [
        'requires_refrigeration' => 'boolean',
        'is_in_global_catalog' => 'boolean',
        'reviewed_at' => 'datetime',
    ];

    protected $appends = ['origen'];

    protected $hidden = ['source'];

    public function getOrigenAttribute(): ?string
    {
        $source = $this->attributes['source'] ?? null;
        $origen = array_search($source, self::ORIGENES, true);

        return $origen === false ? $source : $origen;
    }

    public function setOrigenAttribute(?string $origen): void
    {
        $this->attributes['source'] = self::ORIGENES[$origen] ?? ($origen ?? 'staff');
    }

    protected static function booted(): void
    {
        // Cada producto nace con su nombre normalizado como alias, salvo que otro ya lo use.
        static::created(function (self $producto) {
            $alias = ProductAlias::normalizar((string) $producto->name);

            if ($alias === '') {
                return;
            }

            $ocupado = ProductAlias::where('alias', $alias)->whereNull('business_id')->first();

            if ($ocupado) {
                // Dos productos distintos con el mismo nombre: ninguno se queda el alias automático.
                if ((int) $ocupado->product_id !== (int) $producto->id && $ocupado->source === 'automatic') {
                    $ocupado->delete();
                }

                return;
            }

            ProductAlias::insertOrIgnore([
                'product_id' => $producto->id,
                'alias' => $alias,
                'business_id' => null,
                'source' => 'automatic',
            ]);
        });
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    /** @return BelongsTo<ProductGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(ProductGroup::class, 'group_id');
    }

    /** @return HasMany<Product, $this> */
    public function hermanas(): HasMany
    {
        return $this->hasMany(self::class, 'group_id', 'group_id')->whereKeyNot($this->getKey());
    }

    /** @return HasMany<ProductBusiness, $this> */
    public function productBusinesses(): HasMany
    {
        return $this->hasMany(ProductBusiness::class, 'product_id');
    }

    /** @return HasMany<OrdersSales, $this> */
    public function sales(): HasMany
    {
        return $this->hasMany(OrdersSales::class, 'product_id', 'products_id');
    }

    /** @return HasMany<OrdersSalesDetail, $this> */
    public function salesDetails(): HasMany
    {
        return $this->hasMany(OrdersSalesDetail::class, 'product_id', 'products_id');
    }

    /** @return BelongsToMany<Business, $this, OfertaEnLaTienda> */
    public function businesses(): BelongsToMany
    {
        return $this->belongsToMany(Business::class, 'business_products', 'product_id', 'business_id')
            ->using(OfertaEnLaTienda::class)
            ->withPivot(['id', 'price', 'qualification', 'sale_unit', 'display_unit', 'is_active']);
    }

    /** @return HasOne<GroceryProduct, $this> */
    public function grocery(): HasOne
    {
        return $this->hasOne(GroceryProduct::class, 'product_id');
    }

    /** @return HasOne<PharmacyProduct, $this> */
    public function pharmacy(): HasOne
    {
        return $this->hasOne(PharmacyProduct::class, 'product_id');
    }

    /** @return HasOne<RestaurantProducts, $this> */
    public function restaurant(): HasOne
    {
        return $this->hasOne(RestaurantProducts::class, 'product_id');
    }

    /** @return HasOne<CarPartsProducts, $this> */
    public function carPart(): HasOne
    {
        return $this->hasOne(CarPartsProducts::class, 'product_id');
    }
}
