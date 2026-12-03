<?php

declare(strict_types=1);

namespace App\Models\Negocio;

use App\Models\Concerns\NombresDeAntes;
use Illuminate\Database\Eloquent\Model;

// El valor de un gasto fijo en un mes concreto (`monthly_expenses`), cuando no fue el de siempre.
/**
 * @property int $id
 * @property int $expense_id
 * @property string $period
 * @property string $amount
 * @property-read int $gasto_id
 * @property-read string $periodo
 * @property-read string $monto
 */
class GastoDelMes extends Model
{
    use NombresDeAntes;

    protected $table = 'monthly_expenses';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'gasto_id' => ['expense_id', 'int'],
        'periodo' => ['period', null],
        'monto' => ['amount', null],
    ];

    protected $fillable = ['expense_id', 'period', 'amount'];

    protected $casts = ['amount' => 'decimal:2'];
}
