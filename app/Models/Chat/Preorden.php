<?php

declare(strict_types=1);

namespace App\Models\Chat;

use App\Services\PreordenDelChat;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

// La preorden del chat en la V3 (ADR-005 §4); `confirmed` quiere decir «ya es venta».
/**
 * @property int $id
 * @property int $chat_id
 * @property int|null $message_id
 * @property int $business_id
 * @property int $buyer_user_id
 * @property int $created_by
 * @property string $origin
 * @property string $status
 * @property bool $is_adjusted
 * @property int|null $sale_id
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, LineaDePreorden> $lineas
 */
class Preorden extends Model
{
    protected $table = 'preorders';

    protected $fillable = [
        'chat_id', 'message_id', 'business_id', 'buyer_user_id', 'created_by', 'origin', 'status', 'is_adjusted',
        'sale_id', 'confirmed_at', 'cancelled_at',
    ];

    protected $casts = [
        'is_adjusted' => 'boolean',
        'confirmed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    // El estado que ve la tarjeta: confirmada por el negocio es `pending` con fecha; pagada es venta.
    public function estado(): string
    {
        return match (true) {
            $this->status === 'cancelled' => PreordenDelChat::CANCELADA,
            $this->status === 'confirmed' => PreordenDelChat::PAGADA,
            $this->confirmed_at !== null => PreordenDelChat::CONFIRMADA,
            default => PreordenDelChat::PENDIENTE,
        };
    }

    public function total(): float
    {
        return round((float) $this->lineas->sum(fn (LineaDePreorden $l) => $l->importe()), 2);
    }

    // Solo lo vigente y en el orden de la tarjeta: lo quitado queda guardado pero no se cobra.
    /** @return HasMany<LineaDePreorden, $this> */
    public function lineas(): HasMany
    {
        return $this->todasLasLineas()->whereNull('removed_at');
    }

    // Con lo quitado: para ver qué tuvo la preorden y quién lo quitó.
    /** @return HasMany<LineaDePreorden, $this> */
    public function todasLasLineas(): HasMany
    {
        return $this->hasMany(LineaDePreorden::class, 'preorder_id')->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<PreordenEvento, $this> */
    public function eventos(): HasMany
    {
        return $this->hasMany(PreordenEvento::class, 'preorder_id');
    }
}
