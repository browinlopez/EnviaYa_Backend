<?php

declare(strict_types=1);

namespace App\Models\Order;

use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use App\Models\Product\Product;
use App\Models\Product\ProductBusiness;
use App\Support\UnidadDeVenta;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// La línea V3 (`sale_items`, en unidades del kardex) leída como `orderssales_detail`.
/**
 * @property int $id
 * @property int $sale_id
 * @property int $business_id
 * @property int $business_product_id
 * @property int $product_id
 * @property string $product_name
 * @property string $quantity
 * @property string|null $requested_quantity
 * @property string|null $requested_by_unit
 * @property string|null $line_total
 * @property Carbon|null $weighed_at
 * @property int|null $weighed_by
 * @property-read int $orderDet_id
 * @property-read int $orderSales_id
 * @property-read int $amount
 * @property-read string $unit_price
 * @property-read string $sale_unit
 * @property-read string|null $pedido_por
 * @property-read string|null $qty_requested
 * @property-read string|null $qty_final
 * @property-read ProductBusiness|null $oferta
 * @property-read Product|null $product
 */
class OrdersSalesDetail extends Audit
{
    use NombresDeAntes;

    protected $table = 'sale_items';

    public $timestamps = false;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'orderDet_id' => ['id', 'int'],
        'orderSales_id' => ['sale_id', 'int'],
    ];

    protected $fillable = [
        'sale_id', 'business_id', 'business_product_id', 'product_id', 'product_name', 'product_sku', 'sale_unit',
        'quantity', 'requested_quantity', 'requested_by_unit', 'unit_price', 'unit_cost', 'weighed_at', 'weighed_by',
    ];

    protected $casts = [
        'weighed_at' => 'datetime',
    ];

    // La unidad de la app depende de la oferta (la libra vive en gramos): viaja con la línea.
    protected $with = ['oferta'];

    public function factor(): int
    {
        return UnidadDeVenta::factor($this->oferta?->display_unit);
    }

    public function alPeso(): bool
    {
        return ($this->attributes['sale_unit'] ?? 'unit') !== 'unit';
    }

    public function porPesar(): bool
    {
        return ($this->attributes['requested_by_unit'] ?? null) === 'cantidad';
    }

    public function getSaleUnitAttribute(?string $valor): string
    {
        return UnidadDeVenta::deLaV3($valor, $this->oferta?->display_unit);
    }

    // Lo que va al peso contaba 1 en `amount`; lo pedido de verdad va en `qty_requested`/`qty_final`.
    public function getAmountAttribute(): int
    {
        return $this->alPeso() ? 1 : (int) round((float) ($this->attributes['quantity'] ?? 0));
    }

    public function getUnitPriceAttribute(mixed $valor): string
    {
        return number_format((float) $valor * $this->factor(), 2, '.', '');
    }

    public function getLineTotalAttribute(mixed $valor): ?string
    {
        return $this->alPeso() && $valor !== null ? number_format((float) $valor, 2, '.', '') : null;
    }

    public function getUnitCostAttribute(mixed $valor): ?string
    {
        return $valor === null ? null : number_format((float) $valor * $this->factor(), 2, '.', '');
    }

    public function getPedidoPorAttribute(): ?string
    {
        return $this->alPeso() ? ($this->attributes['requested_by_unit'] ?? null) : null;
    }

    public function getQtyRequestedAttribute(): ?string
    {
        $pedida = $this->attributes['requested_quantity'] ?? null;

        return $this->alPeso() && $pedida !== null ? $this->enLaUnidadDeLaApp((float) $pedida) : null;
    }

    public function getQtyFinalAttribute(): ?string
    {
        return $this->alPeso() && $this->weighed_at !== null
            ? $this->enLaUnidadDeLaApp((float) $this->attributes['quantity'])
            : null;
    }

    /** @return BelongsTo<OrdersSales, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(OrdersSales::class, 'sale_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /** @return BelongsTo<ProductBusiness, $this> */
    public function oferta(): BelongsTo
    {
        return $this->belongsTo(ProductBusiness::class, 'business_product_id')->without(['disponibilidad', 'lote']);
    }

    private function enLaUnidadDeLaApp(float $cantidad): string
    {
        return number_format($cantidad / $this->factor(), 3, '.', '');
    }
}
