<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;
use Illuminate\Support\Carbon;

// Un gasto o un ingreso anotado a mano. No se borra: se anula, y el motivo queda.
/**
 * @property int $id
 * @property int $complex_id
 * @property string $kind
 * @property int $category_id
 * @property Carbon $happened_on
 * @property string $description
 * @property string|null $supplier
 * @property string $amount
 * @property int|null $created_by
 * @property Carbon|null $voided_at
 * @property int|null $voided_by
 * @property string|null $void_reason
 * @property Carbon $created_at
 */
class ComplexLedgerEntry extends Audit
{
    protected $table = 'complex_ledger_entries';

    protected $fillable = [
        'complex_id', 'kind', 'category_id', 'happened_on', 'description', 'supplier', 'amount', 'created_by', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected $casts = ['happened_on' => 'date', 'voided_at' => 'datetime'];
}
