<?php

declare(strict_types=1);

namespace App\Models\Payment;

use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use App\Models\Order\OrdersSales;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// El cobro que se abre con la pasarela; la referencia es única por proveedor (ADR-006 §2).
/**
 * @property int $id
 * @property int $sale_id
 * @property string $provider
 * @property string $provider_reference
 * @property string $amount
 * @property string $currency
 * @property string $status
 * @property array<string, mixed>|null $payload
 * @property array<string, mixed>|null $response
 * @property-read string $bold_reference_id
 * @property-read OrdersSales|null $order
 */
class PaymentIntent extends Audit
{
    use HasFactory;
    use NombresDeAntes;

    protected $table = 'payment_intents';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'orderSales_id' => ['sale_id', 'int'],
        'bold_reference_id' => ['provider_reference', null],
    ];

    protected $fillable = ['sale_id', 'provider', 'provider_reference', 'amount', 'currency', 'status', 'payload', 'response'];

    protected $casts = [
        'amount' => 'decimal:2',
        'payload' => 'array',
        'response' => 'array',
    ];

    /** @return BelongsTo<OrdersSales, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(OrdersSales::class, 'sale_id');
    }

    /** @return HasMany<PaymentTransaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class, 'payment_intent_id');
    }
}
