<?php

declare(strict_types=1);

namespace App\Models\Operacion;

use App\Models\Audit\Audit;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

// Ajuste de un corte en borrador; `guard_settlement_adjustment` solo deja crearlo o anularlo.
/**
 * @property int $id
 * @property int $settlement_id
 * @property float|string $amount
 * @property string $reason
 * @property int $created_by
 * @property Carbon|null $voided_at
 * @property int|null $voided_by
 * @property int|null $return_id
 */
class SettlementAdjustment extends Audit
{
    protected $table = 'settlement_adjustments';

    public $timestamps = false;

    protected $fillable = ['settlement_id', 'amount', 'reason', 'created_by', 'return_id'];

    protected $casts = [
        'settlement_id' => 'integer',
        'amount' => 'decimal:2',
        'created_by' => 'integer',
        'voided_by' => 'integer',
        'created_at' => 'datetime',
        'voided_at' => 'datetime',
    ];

    /** @return array<string, mixed> */
    public function toArray()
    {
        $datos = parent::toArray();
        unset($datos['autor'], $datos['anulador']);
        $datos['created_by_name'] = $this->autor?->name;
        $datos['voided_by_name'] = $this->anulador?->name;

        return $datos;
    }

    /** @return BelongsTo<User, $this> */
    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function anulador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }
}
