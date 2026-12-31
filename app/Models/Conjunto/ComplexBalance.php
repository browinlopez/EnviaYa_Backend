<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;

// Un renglón de la cartera. Quitarlo lo desactiva; la auditoría guarda quién lo cambió.
/**
 * @property int $id
 * @property int $sheet_id
 * @property int $complex_unit_id
 * @property string $concept
 * @property string $period
 * @property string $amount
 */
class ComplexBalance extends Audit
{
    /** @var list<string> */
    protected $auditInclude = ['complex_unit_id', 'concept', 'period', 'amount', 'ended_at'];

    protected $table = 'complex_balances';

    protected $fillable = ['sheet_id', 'complex_unit_id', 'concept', 'period', 'amount', 'ended_at'];

    protected $casts = ['ended_at' => 'datetime'];
}
