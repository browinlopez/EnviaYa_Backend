<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;
use Illuminate\Support\Carbon;

// Lo que el sistema le cobra a un apartamento. No se corrige ni se borra: se anula con motivo.
/**
 * @property int $id
 * @property int $complex_id
 * @property int $complex_unit_id
 * @property string $kind
 * @property string $amount
 * @property Carbon $charged_on
 * @property Carbon|null $voided_at
 */
class ComplexCharge extends Audit
{
    public const CUOTA = 'cuota';

    public const FIJO = 'fijo';

    public const INTERES = 'interes';

    public const MULTA = 'multa';

    // No generan intereses, y un pago los cubre primero.
    public const ACCESORIOS = [self::INTERES, self::MULTA];

    protected $table = 'complex_charges';

    protected $fillable = ['complex_id', 'complex_unit_id', 'run_id', 'kind', 'concept', 'period', 'amount', 'charged_on', 'voided_at', 'void_reason'];

    protected $casts = ['charged_on' => 'date', 'voided_at' => 'datetime'];
}
