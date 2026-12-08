<?php

declare(strict_types=1);

namespace App\Models\Payment;

use App\Models\Audit\Audit;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;

// Un aviso de la pasarela; el único por proveedor y aviso es el que descarta los repetidos.
/**
 * @property int $id
 * @property string $provider
 * @property string $notification_id
 * @property string $event_type
 * @property string $reference_id
 * @property array<string, mixed> $payload
 * @property int|null $payment_intent_id
 * @property Carbon|null $processed_at
 * @property string|null $processing_error
 */
class PaymentEvent extends Audit
{
    use HasFactory;

    protected $table = 'payment_events';

    protected $fillable = [
        'provider', 'notification_id', 'event_type', 'reference_id', 'payload', 'received_at', 'payment_intent_id',
        'processed_at', 'processing_error',
    ];

    protected $casts = [
        'payload' => 'array',
        'received_at' => 'datetime',
        'processed_at' => 'datetime',
    ];
}
