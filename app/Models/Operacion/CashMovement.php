<?php

declare(strict_types=1);

namespace App\Models\Operacion;

use App\Models\Concerns\NombresDeAntes;
use App\Models\Domiciliary;
use App\Models\Order\OrdersSales;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// El libro de efectivo con signo: el saldo es la suma (`v_courier_cash_balances`), auditable.
/**
 * @property int $id
 * @property int $courier_id
 * @property string $type
 * @property string $amount
 * @property int|null $sale_id
 * @property int|null $deposit_id
 * @property int|null $payment_id
 * @property Carbon|null $created_at
 * @property-read int $domiciliary_id
 * @property-read int|null $order_id
 */
class CashMovement extends Model
{
    use NombresDeAntes {
        toArray as private toArrayDeAntes;
    }

    protected $table = 'cash_movements';

    public const RECAUDO = 'collection';

    public const CONSIGNACION = 'deposit';

    // Nadie lo escribe todavía: un ajuste nunca cuenta como plata recaudada para una tienda.
    public const AJUSTE = 'adjustment';

    // La app sigue leyendo el tipo en español.
    public const TIPOS_DE_ANTES = [self::RECAUDO => 'recaudo', self::CONSIGNACION => 'consignacion', self::AJUSTE => 'ajuste'];

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'domiciliary_id' => ['courier_id', 'int'],
        'order_id' => ['sale_id', 'int'],
    ];

    protected $fillable = ['domiciliary_id', 'type', 'amount', 'order_id', 'deposit_id', 'payment_id', 'notes', 'created_by'];

    protected $casts = ['amount' => 'decimal:2'];

    public function tipoDeAntes(): string
    {
        return self::TIPOS_DE_ANTES[$this->type] ?? $this->type;
    }

    /** @return array<string, mixed> */
    public function toArray()
    {
        $datos = $this->toArrayDeAntes();

        if (isset($datos['type'])) {
            $datos['type'] = $this->tipoDeAntes();
        }

        return $datos;
    }

    /** @return BelongsTo<Domiciliary, $this> */
    public function domiciliary(): BelongsTo
    {
        return $this->belongsTo(Domiciliary::class, 'courier_id');
    }

    /** @return BelongsTo<OrdersSales, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(OrdersSales::class, 'sale_id');
    }

    /** @return BelongsTo<CashDeposit, $this> */
    public function deposit(): BelongsTo
    {
        return $this->belongsTo(CashDeposit::class, 'deposit_id');
    }
}
