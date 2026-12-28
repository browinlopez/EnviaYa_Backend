<?php

declare(strict_types=1);

namespace App\Models\Payment;

use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use App\Models\Order\OrdersSales;
use App\Services\Devoluciones\SaldoAFavor;
use App\Support\CaducidadDelQr;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

// Lo cobrado de verdad (ADR-006): el intento, lo que dijo la pasarela y la devolución van aparte.
/**
 * @property int $id
 * @property int $sale_id
 * @property int $business_id
 * @property int $payment_method_id
 * @property int|null $payment_form_id
 * @property int|null $payment_intent_id
 * @property int|null $payment_transaction_id
 * @property string|null $provider
 * @property string|null $provider_payment_id
 * @property string $status
 * @property string $amount
 * @property string $currency
 * @property string $idempotency_key
 * @property string $gateway_fee
 * @property string|null $cash_tendered
 * @property Carbon|null $paid_at
 * @property Carbon|null $created_at
 * @property-read int $payment_status
 * @property-read Carbon|null $payment_date
 * @property-read string|null $redirect_url
 * @property-read string|null $qr_payload
 * @property-read Carbon|null $qr_expires_at
 * @property-read string|null $refund_status
 * @property-read PaymentIntent|null $intent
 * @property-read PaymentTransaction|null $transaction
 */
class Payment extends Audit
{
    use HasFactory;
    use NombresDeAntes {
        toArray as private toArrayDeAntes;
    }

    protected $table = 'payments';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'payments_id' => ['id', 'int'],
        'orderSales_id' => ['sale_id', 'int'],
        'methods_id' => ['payment_method_id', 'int'],
        'forms_id' => ['payment_form_id', 'int'],
    ];

    public $timestamps = true;

    // En la V3 solo `succeeded` (con `paid_at`) es plata recibida; lo exige `guard_payment`.
    public const COBRADOS = ['succeeded'];

    public const METODO_TARJETA = 2;

    /**
     * LA FORMA DE PAGO REAL DE UNA VENTA: el `id` del pago que manda, como subconsulta SQL.
     *
     * Era «el último pago», y con el QR de la puerta el último no es cómo se pagó: mientras el
     * cliente no lo paga el pedido sigue siendo efectivo por cobrar, y si Bold lo rechaza vuelve
     * a efectivo. Por eso manda el pago cobrado; si no hay, el último que no sea un QR de la
     * puerta sin pagar. La usan `OrdersSales::pago`, la lista del panel, el historial y los
     * reportes: todos leen el mismo dato.
     */
    public static function vigenteSql(string $venta): string
    {
        // El saldo a favor va de último: con él, la forma de pago es lo que falta por cobrar.
        return "(SELECT pv.id FROM payments pv WHERE pv.sale_id = {$venta} ORDER BY "
            .'(pv.payment_method_id = '.SaldoAFavor::METODO.') ASC, '
            ."(pv.status = 'succeeded') DESC, "
            // El COALESCE no es adorno: sin intento el IN da NULL, y NULL se ordena al final.
            ."COALESCE(pv.status <> 'succeeded' AND pv.payment_intent_id IN (SELECT pi.id FROM payment_intents pi "
            ."WHERE pi.sale_id = pv.sale_id AND pi.provider_reference LIKE 'DOM-%'), false) ASC, "
            .'pv.id DESC LIMIT 1)';
    }

    protected $fillable = [
        'sale_id', 'business_id', 'payment_method_id', 'payment_form_id', 'payment_intent_id',
        'payment_transaction_id', 'provider', 'provider_payment_id', 'amount', 'currency', 'status',
        'idempotency_key', 'paid_at', 'gateway_fee', 'cash_tendered',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'gateway_fee' => 'decimal:2',
        'cash_tendered' => 'decimal:2',
        'paid_at' => 'datetime',
    ];

    // La clave `payments` del pedido seguía trayendo estas, que en la V3 salen de otras tablas.
    protected $appends = ['payment_status', 'payment_date', 'refund_status', 'redirect_url', 'qr_payload', 'qr_expires_at'];

    protected $hidden = ['idempotency_key', 'intent', 'transaction', 'devoluciones'];

    public function getPaymentStatusAttribute(): int
    {
        return ($this->attributes['status'] ?? null) === 'succeeded' ? 1 : 0;
    }

    public function getPaymentDateAttribute(): ?Carbon
    {
        return $this->paid_at ?? $this->created_at;
    }

    public function getRedirectUrlAttribute(): ?string
    {
        return $this->siguientePaso()['redirect_url'] ?? null;
    }

    public function getQrPayloadAttribute(): ?string
    {
        $siguiente = $this->siguientePaso();

        return $siguiente['qr_payload'] ?? ($siguiente['qr']['payload'] ?? null);
    }

    public function getQrExpiresAtAttribute(): ?Carbon
    {
        return CaducidadDelQr::desde($this->siguientePaso());
    }

    // El vocabulario de antes: anulada, solicitada, devuelta, manual, pendiente o rechazada.
    public function getRefundStatusAttribute(): ?string
    {
        $devolucion = $this->loadMissing('devoluciones')->devoluciones->sortByDesc('id')->first();

        return $devolucion?->comoAntes((int) $this->payment_method_id);
    }

    // Lo que la app leía en `status`: el pago cobrado decía `approved`, como en MySQL.
    public function estadoComoAntes(): string
    {
        return match ($this->attributes['status'] ?? 'pending') {
            'succeeded' => 'approved',
            'failed' => 'rejected',
            'cancelled' => 'cancelled',
            default => $this->payment_intent_id !== null
                ? strtolower((string) ($this->laTransaccion()?->response['status'] ?? 'running'))
                : 'pending',
        };
    }

    /** @return array<string, mixed> */
    public function toArray()
    {
        return ['status' => $this->estadoComoAntes()] + $this->toArrayDeAntes();
    }

    /** @return array<string, mixed> */
    private function siguientePaso(): array
    {
        $respuesta = $this->laTransaccion()?->response;

        return is_array($respuesta['next_actions'] ?? null) ? $respuesta['next_actions'] : [];
    }

    // El efectivo y el fiado no tienen transacción: ni se consulta.
    private function laTransaccion(): ?PaymentTransaction
    {
        return $this->payment_intent_id === null ? null : $this->loadMissing('transaction')->transaction;
    }

    /** @return BelongsTo<OrdersSales, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(OrdersSales::class, 'sale_id');
    }

    /** @return BelongsTo<PaymentIntent, $this> */
    public function intent(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class, 'payment_intent_id');
    }

    // La transacción de la pasarela de este pago: la capturada o, mientras espera, la última.
    /** @return HasOne<PaymentTransaction, $this> */
    public function transaction(): HasOne
    {
        return $this->hasOne(PaymentTransaction::class, 'payment_intent_id', 'payment_intent_id')->latestOfMany('id');
    }

    /** @return HasMany<PaymentRefund, $this> */
    public function devoluciones(): HasMany
    {
        return $this->hasMany(PaymentRefund::class, 'payment_id');
    }

    /** @return BelongsTo<PaymentMethods, $this> */
    public function method(): BelongsTo
    {
        return $this->belongsTo(PaymentMethods::class, 'payment_method_id');
    }

    /** @return BelongsTo<PaymentForms, $this> */
    public function form(): BelongsTo
    {
        return $this->belongsTo(PaymentForms::class, 'payment_form_id');
    }
}
