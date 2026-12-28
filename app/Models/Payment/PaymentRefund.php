<?php

declare(strict_types=1);

namespace App\Models\Payment;

use App\Models\Audit\Audit;
use App\Services\Devoluciones\RegistroDeLaDevolucion;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// La devolución de un pago (ADR-006 §3), total o parcial; el tope lo pone `guard_payment_refund`.
/**
 * @property int $id
 * @property int $payment_id
 * @property string $amount
 * @property string $status
 * @property string|null $provider_refund_id
 * @property string $idempotency_key
 * @property string $reason
 * @property int|null $requested_by
 * @property Carbon|null $created_at
 * @property Carbon|null $confirmed_at
 * @property int|null $return_id
 */
class PaymentRefund extends Audit
{
    protected $table = 'payment_refunds';

    public $timestamps = false;

    // La anulación del mismo día no trae id de Bold: se marca con la transacción anulada.
    public const PREFIJO_ANULACION = 'void:';

    protected $fillable = [
        'payment_id', 'amount', 'status', 'provider_refund_id', 'idempotency_key', 'reason', 'requested_by',
        'created_at', 'confirmed_at', 'return_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'created_at' => 'datetime',
        'confirmed_at' => 'datetime',
    ];

    // Lo que decía `payments.refund_status`; Bold devuelve solo la tarjeta, lo demás va a mano.
    public function comoAntes(int $metodoId): string
    {
        $referencia = (string) $this->provider_refund_id;

        return match (true) {
            $this->status === 'succeeded' && str_starts_with($referencia, self::PREFIJO_ANULACION) => 'anulada',
            $this->status === 'succeeded' => 'devuelta',
            in_array($this->status, ['failed', 'cancelled'], true) => 'rechazada',
            str_starts_with($referencia, RegistroDeLaDevolucion::POR_LA_TIENDA) => 'de_la_tienda',
            $referencia !== '' => 'solicitada',
            $metodoId === Payment::METODO_TARJETA => 'pendiente',
            default => 'manual',
        };
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }
}
