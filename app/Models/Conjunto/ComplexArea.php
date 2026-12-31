<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;

// Una zona común que se reserva por franjas: salón social, BBQ, cancha.
/**
 * @property list<int> $weekdays
 */
class ComplexArea extends Model
{
    protected $table = 'complex_areas';

    protected $fillable = ['complex_id', 'name', 'capacity', 'opens_at', 'closes_at', 'weekdays', 'slot_minutes', 'rules', 'is_active', 'requires_approval'];

    // Todos los días hasta que el conjunto escoja los suyos.
    protected $attributes = ['weekdays' => '[1,2,3,4,5,6,7]'];

    protected $casts = ['weekdays' => 'array', 'capacity' => 'integer', 'slot_minutes' => 'integer', 'is_active' => 'boolean', 'requires_approval' => 'boolean'];
}
