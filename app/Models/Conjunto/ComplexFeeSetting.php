<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;
use Illuminate\Support\Carbon;

// Cómo se cobra la cuota de cada mes. Cambiarla queda en la auditoría.
/**
 * @property int $complex_id
 * @property bool $is_on
 * @property string $mode
 * @property string|null $month_total
 * @property string|null $equal_amount
 * @property string $concept
 * @property int $charge_day
 * @property Carbon|null $first_period
 * @property bool $late_on
 * @property Carbon|null $late_from
 * @property int $grace_days
 */
class ComplexFeeSetting extends Audit
{
    public const POR_COEFICIENTE = 'coeficiente';

    public const IGUAL = 'igual';

    protected $table = 'complex_fee_settings';

    protected $primaryKey = 'complex_id';

    public $incrementing = false;

    protected $fillable = ['complex_id', 'is_on', 'mode', 'month_total', 'equal_amount', 'concept', 'charge_day', 'first_period', 'late_on', 'late_from', 'grace_days'];

    protected $casts = ['is_on' => 'boolean', 'charge_day' => 'integer', 'first_period' => 'date', 'late_on' => 'boolean', 'late_from' => 'date', 'grace_days' => 'integer'];

    protected $attributes = ['is_on' => false, 'mode' => self::POR_COEFICIENTE, 'concept' => 'Cuota de administración', 'charge_day' => 1, 'late_on' => false, 'grace_days' => 0];

    public static function de(int $complexId): self
    {
        return self::find($complexId) ?? new self(['complex_id' => $complexId]);
    }

    /** @return array<string, mixed> */
    public function ficha(): array
    {
        return [
            'is_on' => $this->is_on, 'mode' => $this->mode, 'concept' => $this->concept, 'charge_day' => $this->charge_day,
            'month_total' => $this->month_total === null ? null : (float) $this->month_total,
            'equal_amount' => $this->equal_amount === null ? null : (float) $this->equal_amount,
            'first_period' => $this->first_period?->format('Y-m'), 'late_on' => $this->late_on, 'grace_days' => $this->grace_days,
        ];
    }
}
