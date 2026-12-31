<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;

// Qué días y a qué horas deja mudarse el conjunto. Los días van como ISO: 1 lunes, 7 domingo.
/**
 * @property int $complex_id
 * @property list<int> $weekdays
 * @property string $opens_at
 * @property string $closes_at
 * @property int $slot_minutes
 * @property int $max_at_once
 * @property int $max_per_unit
 * @property bool $requires_approval
 * @property string|null $rules
 */
class ComplexMoveSetting extends Model
{
    protected $table = 'complex_move_settings';

    protected $primaryKey = 'complex_id';

    public $incrementing = false;

    protected $fillable = ['complex_id', 'weekdays', 'opens_at', 'closes_at', 'slot_minutes', 'max_at_once', 'max_per_unit', 'requires_approval', 'rules'];

    protected $casts = ['weekdays' => 'array', 'slot_minutes' => 'integer', 'max_at_once' => 'integer', 'max_per_unit' => 'integer', 'requires_approval' => 'boolean'];
}
