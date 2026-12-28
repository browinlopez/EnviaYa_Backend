<?php

declare(strict_types=1);

namespace App\Models\Operacion;

use App\Models\Concerns\NombresDeAntes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Una venta dentro de un corte; la V3 la ata a la venta (`sale_id`) y al tipo del corte.
/**
 * @property int $id
 * @property int $settlement_id
 * @property int $sale_id
 */
class SettlementItem extends Model
{
    use NombresDeAntes;

    protected $table = 'settlement_items';

    public $timestamps = false;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = ['order_id' => ['sale_id', 'int']];

    protected $fillable = ['settlement_id', 'sale_id', 'settlement_type', 'gross', 'delivery_fee', 'discount', 'credit', 'net', 'returned'];

    protected $hidden = ['settlement_type'];

    protected $casts = [
        'settlement_id' => 'integer',
        'sale_id' => 'integer',
        'gross' => 'decimal:2',
        'delivery_fee' => 'decimal:2',
        'discount' => 'decimal:2',
        'credit' => 'decimal:2',
        'net' => 'decimal:2',
        'returned' => 'decimal:2',
    ];

    /** @return BelongsTo<Settlement, $this> */
    public function settlement(): BelongsTo
    {
        return $this->belongsTo(Settlement::class, 'settlement_id');
    }
}
