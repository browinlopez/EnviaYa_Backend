<?php

declare(strict_types=1);

namespace App\Models\Invoice;

use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// El comprobante V3 (`invoices`) con las claves de antes; anular no borra: marca estado y motivo.
/**
 * @property int $id
 * @property int|null $sale_id
 * @property int|null $business_id
 * @property int|null $buyer_id
 * @property int|null $payment_id
 * @property string|null $payment_provider
 * @property string|null $payment_reference
 * @property string $invoice_number
 * @property Carbon|null $invoice_date
 * @property string|null $subtotal
 * @property string|null $discount
 * @property string $delivery_fee
 * @property string $courier_fee
 * @property string|null $iva
 * @property string|null $total
 * @property string $currency
 * @property array<string, mixed>|null $snapshot
 * @property int $status
 * @property string|null $void_reason
 * @property Carbon|null $voided_at
 * @property int|null $voided_by
 * @property string|null $notes
 * @property-read int $invoice_id
 * @property-read int|null $orderSales_id
 * @property-read int|null $busines_id
 * @property-read int|null $payments_id
 * @property-read string|null $descuento
 * @property-read string $domicilio
 * @property-read string $domiciliary_fee
 * @property-read int $state
 */
class Invoice extends Audit
{
    use NombresDeAntes;

    protected $table = 'invoices';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'invoice_id' => ['id', 'int'],
        'orderSales_id' => ['sale_id', 'int'],
        'busines_id' => ['business_id', 'int'],
        'payments_id' => ['payment_id', 'int'],
        'descuento' => ['discount', null],
        'domicilio' => ['delivery_fee', null],
        'domiciliary_fee' => ['courier_fee', null],
        'state' => ['status', 'int'],
    ];

    // Sin `void_*`: anular pasa por `FacturaService::anular()`, nunca por un `update()` cualquiera.
    protected $fillable = [
        'sale_id', 'business_id', 'buyer_id', 'payment_id', 'payment_provider', 'payment_reference',
        'invoice_number', 'invoice_date', 'subtotal', 'discount', 'iva', 'delivery_fee', 'courier_fee',
        'total', 'currency', 'snapshot', 'status', 'notes',
    ];

    protected $casts = [
        'invoice_date' => 'datetime',
        'voided_at' => 'datetime',
        'subtotal' => 'decimal:2',
        'discount' => 'decimal:2',
        'delivery_fee' => 'decimal:2',
        'courier_fee' => 'decimal:2',
        'iva' => 'decimal:2',
        'total' => 'decimal:2',
        'snapshot' => 'array',
    ];

    public function estaAnulada(): bool
    {
        return (int) $this->status === 0;
    }

    /** @return BelongsTo<OrdersSales, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(OrdersSales::class, 'sale_id');
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }
}
