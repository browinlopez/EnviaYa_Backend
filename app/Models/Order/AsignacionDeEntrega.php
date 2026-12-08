<?php

declare(strict_types=1);

namespace App\Models\Order;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

// Qué domiciliario lleva la entrega; cada cambio de domiciliario es una fila nueva (ADR-007 §1).
/**
 * @property int $id
 * @property int $sale_id
 * @property int $business_id
 * @property int $courier_id
 * @property int|null $assigned_by
 * @property Carbon|null $assigned_at
 * @property Carbon|null $ended_at
 * @property string|null $end_reason
 */
class AsignacionDeEntrega extends Model
{
    protected $table = 'delivery_assignments';

    public const DEVUELTO = 'returned_to_store';

    public $timestamps = false;

    protected $fillable = ['sale_id', 'business_id', 'courier_id', 'assigned_by', 'assigned_at', 'ended_at', 'end_reason'];

    protected $casts = [
        'assigned_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    // La que el domiciliario devolvió a la tienda ya no lo hace responsable del pedido.
    /** @param Builder<AsignacionDeEntrega> $query */
    public function scopeNoDevuelta(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('delivery_assignments.end_reason')
            ->orWhere('delivery_assignments.end_reason', '<>', self::DEVUELTO));
    }
}
