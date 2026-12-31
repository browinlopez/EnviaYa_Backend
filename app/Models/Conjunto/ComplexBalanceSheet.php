<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;
use Illuminate\Support\Carbon;

// La cartera vigente del conjunto: su fecha de corte y quién la puede ver. Una sola, sin histórico.
/**
 * @property int $complex_id
 * @property Carbon|null $cutoff_date
 * @property bool $tenants_can_see
 * @property Carbon|null $uploaded_at
 */
class ComplexBalanceSheet extends Audit
{
    /** @var list<string> */
    protected $auditInclude = ['cutoff_date', 'tenants_can_see'];

    protected $table = 'complex_balance_sheets';

    protected $primaryKey = 'complex_id';

    public $incrementing = false;

    protected $fillable = ['complex_id', 'cutoff_date', 'tenants_can_see', 'uploaded_by', 'uploaded_at'];

    protected $attributes = ['tenants_can_see' => false];

    protected $casts = ['cutoff_date' => 'date', 'tenants_can_see' => 'boolean', 'uploaded_at' => 'datetime'];
}
