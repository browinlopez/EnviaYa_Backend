<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;
use Illuminate\Support\Carbon;

// Un pago de la administración. No se borra: se rechaza o se anula, y el motivo queda.
/**
 * @property int $id
 * @property int $complex_id
 * @property int $complex_unit_id
 * @property string $amount
 * @property Carbon $paid_on
 * @property string $method
 * @property string $channel
 * @property string|null $reference
 * @property string|null $note
 * @property string $status
 * @property int|null $receipt_number
 * @property string|null $decision_note
 * @property int|null $created_by
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property Carbon|null $voided_at
 * @property Carbon $created_at
 */
class ComplexPayment extends Audit
{
    public const POR_CONFIRMAR = 'por_confirmar';

    public const CONFIRMADO = 'confirmado';

    public const RECHAZADO = 'rechazado';

    public const ANULADO = 'anulado';

    public const ESTADOS = [self::POR_CONFIRMAR, self::CONFIRMADO, self::RECHAZADO, self::ANULADO];

    public const METODOS = ['transferencia', 'consignacion', 'efectivo', 'otro'];

    // Por dónde llegó; el pago en línea sumará el suyo.
    public const DE_LA_APP = 'app';

    public const DE_LA_ADMINISTRACION = 'administracion';

    protected $table = 'complex_payments';

    protected $fillable = [
        'complex_id', 'complex_unit_id', 'amount', 'paid_on', 'method', 'channel', 'reference', 'note',
        'status', 'receipt_number', 'decision_note', 'created_by', 'decided_by', 'decided_at', 'voided_at',
    ];

    protected $casts = ['paid_on' => 'date', 'decided_at' => 'datetime', 'voided_at' => 'datetime', 'receipt_number' => 'integer'];

    /** «R-000123» */
    public function recibo(): ?string
    {
        return $this->receipt_number === null ? null : 'R-'.str_pad((string) $this->receipt_number, 6, '0', STR_PAD_LEFT);
    }
}
