<?php

declare(strict_types=1);

namespace App\Models\Order;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// La entrega o recogida de una venta (`sale_fulfillments`): de aquí salen los relojes del pedido.
/**
 * @property int $id
 * @property int $sale_id
 * @property int $business_id
 * @property string $type
 * @property string $status
 * @property Carbon|null $scheduled_at
 * @property int|null $promised_minutes
 * @property Carbon|null $ready_at
 * @property Carbon|null $dispatched_at
 * @property Carbon|null $arrived_at
 * @property Carbon|null $fulfilled_at
 * @property string|null $route_polyline
 * @property Carbon|null $route_traced_at
 * @property string|null $delivery_pin_hash
 * @property int $pin_attempts
 * @property Carbon|null $reminded_at
 * @property Carbon|null $reminded_15_at
 */
class EntregaDeLaVenta extends Model
{
    protected $table = 'sale_fulfillments';

    public $timestamps = false;

    protected $fillable = [
        'sale_id', 'business_id', 'type', 'status', 'scheduled_at', 'promised_minutes', 'ready_at', 'dispatched_at',
        'arrived_at', 'fulfilled_at', 'route_polyline', 'route_traced_at', 'delivery_pin_hash', 'pin_attempts',
        'reminded_at', 'reminded_15_at',
    ];

    protected $hidden = ['delivery_pin_hash'];

    protected $casts = [
        'scheduled_at' => 'datetime',
        'promised_minutes' => 'integer',
        'ready_at' => 'datetime',
        'dispatched_at' => 'datetime',
        'arrived_at' => 'datetime',
        'fulfilled_at' => 'datetime',
        'route_traced_at' => 'datetime',
        'pin_attempts' => 'integer',
        'reminded_at' => 'datetime',
        'reminded_15_at' => 'datetime',
    ];

    /** @return BelongsTo<OrdersSales, $this> */
    public function venta(): BelongsTo
    {
        return $this->belongsTo(OrdersSales::class, 'sale_id');
    }
}
