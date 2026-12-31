<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;
use Illuminate\Support\Carbon;

// Un corte de cartera. Todos quedan guardados; el vecino solo ve el vigente.
/**
 * @property int $id
 * @property int $complex_id
 * @property Carbon $cutoff_date
 * @property string $source
 * @property bool $is_current
 * @property Carbon $created_at
 */
class ComplexBalanceSheet extends Audit
{
    public const EXCEL = 'excel';

    public const A_MANO = 'manual';

    /** @var list<string> */
    protected $auditInclude = ['cutoff_date', 'source', 'is_current'];

    protected $table = 'complex_balance_sheets';

    protected $fillable = ['complex_id', 'cutoff_date', 'source', 'is_current', 'created_by'];

    protected $casts = ['cutoff_date' => 'date', 'is_current' => 'boolean'];
}
