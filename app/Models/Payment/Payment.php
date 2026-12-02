<?php

declare(strict_types=1);

namespace App\Models\Payment;

use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use App\Models\Order\OrdersSales;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

// El pago V3: la venta deja aquí su medio (ADR-005); el cobro en línea es del módulo 3.5.
/**
 * @property int $id
 * @property int $sale_id
 * @property int $payment_method_id
 * @property int|null $payment_form_id
 * @property string $status
 * @property string $amount
 * @property string|null $cash_tendered
 */
class Payment extends Audit
{
    use HasFactory;
    use NombresDeAntes;

    protected $table = 'payments';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'payments_id' => ['id', 'int'],
        'orderSales_id' => ['sale_id', 'int'],
        'methods_id' => ['payment_method_id', 'int'],
        'forms_id' => ['payment_form_id', 'int'],
    ];

    public $timestamps = true;

    /**
     * LOS VALORES DE `status` QUE SIGNIFICAN QUE LA PLATA ENTRÓ.
     *
     * SON DOS PERO SOLO UNO EXISTE. Medido el 14 de noviembre de 2026 contra
     * la base: 187 filas cobradas, TODAS con `approved`, tanto las de Bold
     * como las de efectivo. `paid` es el vocabulario de OTRA columna
     * --`orderssales.payment_state`, que sí lo escribe en tres servicios--
     * y se colló aquí al escribir la condición.
     *
     * Se queda igualmente: `whereIn` con un valor que nunca aparece da
     * exactamente el mismo resultado que el `where` de un solo valor, así que
     * quitarlo no compra nada y sería tocar la condición de la que cuelga el
     * tablero. Lo que no se queda es la duda: está medido.
     *
     * Estaba como `private const PAGO_OK` en el rasgo `AyudasDeAdmin` --y por
     * tanto repetida en sus diez consumidores-- más un literal suelto en
     * `FacturaService`. Va en el modelo de pagos porque describe una columna
     * de `payments`, que es lo que §07 dice que hace un modelo.
     */
    public const COBRADOS = ['approved', 'paid'];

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
        'provider_snapshot' => 'array',
        'refund_snapshot' => 'array',
        'refunded_at' => 'datetime',
        'payment_date' => 'datetime',
        'qr_expires_at' => 'datetime',
    ];

    /** @return BelongsTo<OrdersSales, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(OrdersSales::class, 'sale_id');
    }

    /** @return HasOne<PaymentIntent, $this> */
    public function intent(): HasOne
    {
        return $this->hasOne(PaymentIntent::class, 'sale_id', 'sale_id');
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
