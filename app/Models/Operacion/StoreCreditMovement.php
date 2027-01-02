<?php

declare(strict_types=1);

namespace App\Models\Operacion;

use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use App\Models\Order\OrdersSales;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Un apunte del fiado: el cargo suma a lo usado, el abono y el reverso restan; no se edita.
/**
 * @property int $id
 * @property int $store_credit_id
 * @property string $type
 * @property string $amount
 * @property int|null $sale_id
 * @property int|null $payment_id
 * @property int|null $refund_id
 * @property string|null $notes
 * @property int|null $receipt_media_id
 * @property string|null $paid_with
 * @property int|null $payment_method_id
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property-read int|null $order_id
 * @property-read int|null $comprobante_media_id
 */
class StoreCreditMovement extends Audit
{
    use NombresDeAntes;

    protected $table = 'store_credit_movements';

    public const CONSUMO = 'charge';

    public const REVERSO = 'reversal';

    public const ABONO = 'repayment';

    // La app y el panel siguen leyendo el tipo en español.
    public const TIPOS_DE_ANTES = [self::CONSUMO => 'consumo', self::REVERSO => 'reverso', self::ABONO => 'abono'];

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'order_id' => ['sale_id', 'int'],
        'comprobante_media_id' => ['receipt_media_id', 'int'],
    ];

    protected $fillable = [
        'store_credit_id', 'type', 'amount', 'sale_id', 'payment_id', 'refund_id', 'notes', 'receipt_media_id', 'created_by',
        'paid_with', 'payment_method_id',
    ];

    protected $casts = ['amount' => 'decimal:2'];

    public function tipoDeAntes(): string
    {
        return self::TIPOS_DE_ANTES[$this->type] ?? $this->type;
    }

    /** @return BelongsTo<StoreCredit, $this> */
    public function credit(): BelongsTo
    {
        return $this->belongsTo(StoreCredit::class, 'store_credit_id');
    }

    /** @return BelongsTo<OrdersSales, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(OrdersSales::class, 'sale_id');
    }
}
