<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;
use Illuminate\Support\Carbon;

// El cobro de un mes a todo el conjunto. Omitido es que el Excel ya traía ese mes.
/**
 * @property int $id
 * @property int $complex_id
 * @property string $kind
 * @property Carbon $period
 * @property string $status
 * @property int $units
 * @property string $total
 * @property string|null $note
 * @property int|null $created_by
 * @property Carbon $created_at
 */
class ComplexChargeRun extends Audit
{
    public const CUOTA = 'cuota';

    public const INTERES = 'interes';

    public const HECHO = 'hecho';

    public const OMITIDO = 'omitido';

    public const ANULADO = 'anulado';

    protected $table = 'complex_charge_runs';

    protected $fillable = ['complex_id', 'kind', 'period', 'status', 'units', 'total', 'note', 'created_by'];

    protected $casts = ['period' => 'date', 'units' => 'integer'];

    /** @return array<string, mixed> */
    public function ficha(): array
    {
        return [
            'id' => $this->id, 'kind' => $this->kind, 'period' => $this->period->format('Y-m'), 'status' => $this->status, 'units' => $this->units,
            'total' => (float) $this->total, 'note' => $this->note, 'automatic' => $this->created_by === null, 'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
