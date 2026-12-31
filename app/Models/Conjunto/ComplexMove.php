<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

// El turno de una mudanza; en un conjunto solo cabe una a la vez.
/**
 * @property int $id
 * @property int $complex_id
 * @property int $complex_unit_id
 * @property string $direction
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property string|null $plate
 * @property string|null $note
 * @property string $status
 * @property string|null $decision_note
 */
class ComplexMove extends Model
{
    public const ENTRADA = 'entrada';

    public const SALIDA = 'salida';

    public const PENDIENTE = 'pendiente';

    public const CONFIRMADA = 'confirmada';

    public const RECHAZADA = 'rechazada';

    public const CANCELADA = 'cancelada';

    public const VIVAS = [self::PENDIENTE, self::CONFIRMADA];

    protected $table = 'complex_moves';

    protected $fillable = [
        'complex_id', 'complex_unit_id', 'direction', 'starts_at', 'ends_at', 'plate', 'note', 'status',
        'created_by', 'decided_by', 'decided_at', 'decision_note', 'cancelled_by', 'cancelled_at',
    ];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'decided_at' => 'datetime', 'cancelled_at' => 'datetime'];
}
