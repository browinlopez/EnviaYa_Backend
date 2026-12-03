<?php

declare(strict_types=1);

namespace App\Models\Operacion;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Un giro de un corte aprobado (ADR-009 §2); el tope acumulado lo cuida `guard_payout`.
/**
 * @property int $id
 * @property int $settlement_id
 * @property float|string $amount
 * @property string $provider
 * @property string|null $provider_reference
 */
class Payout extends Model
{
    protected $table = 'payouts';

    public $timestamps = false;

    protected $fillable = ['settlement_id', 'amount', 'status', 'provider', 'provider_reference', 'idempotency_key', 'paid_at'];

    protected $hidden = ['idempotency_key', 'currency'];

    protected $casts = [
        'settlement_id' => 'integer',
        'amount' => 'decimal:2',
        'paid_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /** @return array<string, mixed> */
    public function toArray()
    {
        $datos = parent::toArray();
        $datos['channel'] = array_search($this->provider, Settlement::CANALES_DE_GIRO, true) ?: $this->provider;
        $datos['reference'] = $this->provider_reference;

        return $datos;
    }

    /** @return BelongsTo<Settlement, $this> */
    public function settlement(): BelongsTo
    {
        return $this->belongsTo(Settlement::class, 'settlement_id');
    }
}
