<?php

declare(strict_types=1);

namespace App\Models\Product;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

// El único lote de una oferta con vencimiento (ADR-004 §4); lo escribe `Inventario\InventarioV3`.
/**
 * @property int $id
 * @property int $business_product_id
 * @property string $lot_code
 * @property Carbon|null $expiration_date
 */
class Lote extends Model
{
    public const CODIGO = 'unico';

    protected $table = 'inventory_batches';

    public const UPDATED_AT = null;

    protected $fillable = ['business_product_id', 'lot_code', 'expiration_date'];

    protected $casts = ['expiration_date' => 'date'];
}
