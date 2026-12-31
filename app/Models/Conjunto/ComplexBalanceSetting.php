<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;

// Si los arrendatarios también ven la cartera de su apartamento.
/**
 * @property int $complex_id
 * @property bool $tenants_can_see
 */
class ComplexBalanceSetting extends Audit
{
    /** @var list<string> */
    protected $auditInclude = ['tenants_can_see'];

    protected $table = 'complex_balance_settings';

    protected $primaryKey = 'complex_id';

    public $incrementing = false;

    protected $fillable = ['complex_id', 'tenants_can_see'];

    protected $casts = ['tenants_can_see' => 'boolean'];
}
