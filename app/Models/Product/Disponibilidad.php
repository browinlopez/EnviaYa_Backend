<?php

declare(strict_types=1);

namespace App\Models\Product;

use Illuminate\Database\Eloquent\Model;

// Solo lectura: la vista V3 que resta lo apartado y lo vencido al saldo físico (ADR-004 §5).
/**
 * @property int $business_product_id
 * @property string $on_hand
 * @property string $reserved
 * @property string $physical_available
 * @property string $sellable_available
 */
class Disponibilidad extends Model
{
    protected $table = 'v_inventory_availability';

    protected $primaryKey = 'business_product_id';

    public $incrementing = false;

    public $timestamps = false;
}
