<?php

declare(strict_types=1);

namespace App\Models\Order;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

// Qué domiciliario lleva la entrega; el detalle de logística es del módulo 3.6.
/**
 * @property int $id
 * @property int $sale_id
 * @property int $business_id
 * @property int $courier_id
 * @property int|null $assigned_by
 * @property Carbon|null $assigned_at
 * @property Carbon|null $ended_at
 */
class AsignacionDeEntrega extends Model
{
    protected $table = 'delivery_assignments';

    public $timestamps = false;

    protected $fillable = ['sale_id', 'business_id', 'courier_id', 'assigned_by', 'assigned_at', 'ended_at', 'end_reason'];

    protected $casts = [
        'assigned_at' => 'datetime',
        'ended_at' => 'datetime',
    ];
}
