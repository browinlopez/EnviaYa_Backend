<?php

declare(strict_types=1);

namespace App\Models\Operacion;

use App\Models\Audit\Audit;
use App\Models\Concerns\NombresDeAntes;
use App\Models\Domiciliary;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Declarar no es entregar: nace pendiente y el saldo solo baja al confirmarlo en el panel.
/**
 * @property int $id
 * @property int $courier_id
 * @property string $channel
 * @property int|null $business_id
 * @property int|null $settlement_id
 * @property string $amount
 * @property string|null $reference
 * @property string|null $idempotency_key
 * @property Carbon|null $deposited_at
 * @property string $status
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property-read int $domiciliary_id
 * @property-read int|null $busines_id
 */
class CashDeposit extends Audit
{
    use NombresDeAntes {
        toArray as private toArrayDeAntes;
    }

    protected $table = 'cash_deposits';

    public const PENDIENTE = 'pending';

    public const CONFIRMADA = 'confirmed';

    public const RECHAZADA = 'rejected';

    // La app y el panel siguen diciendo el estado y el canal en español.
    public const ESTADOS_DE_ANTES = [self::PENDIENTE => 'pendiente', self::CONFIRMADA => 'confirmada', self::RECHAZADA => 'rechazada'];

    public const ESTADOS = ['pendiente', 'confirmada', 'rechazada'];

    /** A quién se le entregó: a la plataforma o a la tienda, en su mostrador. */
    public const CONSIGNACION = 'bank_deposit';

    public const MOSTRADOR = 'store_counter';

    public const CANALES_DE_ANTES = [self::CONSIGNACION => 'consignacion', self::MOSTRADOR => 'mostrador'];

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'domiciliary_id' => ['courier_id', 'int'],
        'busines_id' => ['business_id', 'int'],
    ];

    protected $fillable = [
        'domiciliary_id', 'channel', 'busines_id', 'settlement_id', 'amount', 'reference', 'idempotency_key',
        'deposited_at', 'receipt_path', 'status', 'confirmed_by', 'confirmed_at', 'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'deposited_at' => 'datetime',
        'confirmed_at' => 'datetime',
    ];

    public static function estadoEnV3(string $deAntes): string
    {
        return array_flip(self::ESTADOS_DE_ANTES)[$deAntes] ?? $deAntes;
    }

    public function getStateAttribute(): string
    {
        return self::ESTADOS_DE_ANTES[$this->status] ?? $this->status;
    }

    public function getCanalAttribute(): string
    {
        return self::CANALES_DE_ANTES[$this->channel] ?? $this->channel;
    }

    /** @return array<string, mixed> */
    public function toArray()
    {
        $datos = $this->toArrayDeAntes();
        unset($datos['status'], $datos['channel']);

        return $datos + ['state' => $this->state, 'canal' => $this->canal];
    }

    /** @return BelongsTo<Domiciliary, $this> */
    public function domiciliary(): BelongsTo
    {
        return $this->belongsTo(Domiciliary::class, 'courier_id');
    }

    /** @return BelongsTo<User, $this> */
    public function confirmadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
