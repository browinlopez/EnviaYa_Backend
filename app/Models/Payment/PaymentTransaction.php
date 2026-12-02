<?php

declare(strict_types=1);

namespace App\Models\Payment;

use App\Models\Audit\Audit;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Lo que respondió la pasarela a un intento; solo se cambia mientras sigue `pending`.
/**
 * @property int $id
 * @property int $payment_intent_id
 * @property int $sale_id
 * @property string|null $provider_transaction_id
 * @property string $method
 * @property string $status
 * @property string $amount
 * @property string $currency
 * @property array<string, mixed>|null $response
 */
class PaymentTransaction extends Audit
{
    use HasFactory;

    protected $table = 'payment_transactions';

    protected $fillable = [
        'payment_intent_id', 'sale_id', 'currency', 'provider_transaction_id', 'method', 'status', 'amount', 'response',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'response' => 'array',
    ];

    /** @return BelongsTo<PaymentIntent, $this> */
    public function intent(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class, 'payment_intent_id');
    }
}
