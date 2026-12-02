<?php

declare(strict_types=1);

namespace App\Models\Order;

use Illuminate\Database\Eloquent\Model;

// El descuento ya calculado al pedir (`sale_discounts`); cupones y promociones son de mercadeo.
/**
 * @property int $id
 * @property int $sale_id
 * @property int|null $coupon_id
 * @property int|null $promotion_id
 * @property string $type
 * @property string $amount
 */
class DescuentoDeLaVenta extends Model
{
    protected $table = 'sale_discounts';

    public const UPDATED_AT = null;

    protected $fillable = [
        'sale_id', 'business_id', 'coupon_id', 'promotion_id', 'type', 'amount', 'funding_source', 'reason',
        'approved_by', 'advertiser_id',
    ];

    protected $casts = ['amount' => 'decimal:2'];
}
