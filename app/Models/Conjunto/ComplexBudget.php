<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;

// Lo que el conjunto piensa gastar en el año en una categoría.
/**
 * @property int $id
 * @property int $complex_id
 * @property int $year
 * @property int $category_id
 * @property string $amount
 */
class ComplexBudget extends Audit
{
    protected $table = 'complex_budgets';

    protected $fillable = ['complex_id', 'year', 'category_id', 'amount'];

    protected $casts = ['year' => 'integer'];
}
