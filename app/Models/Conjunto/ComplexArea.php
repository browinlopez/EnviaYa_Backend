<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;

// Una zona común que se reserva por franjas: salón social, BBQ, cancha.
class ComplexArea extends Model
{
    protected $table = 'complex_areas';

    protected $fillable = ['complex_id', 'name', 'capacity', 'opens_at', 'closes_at', 'slot_minutes', 'rules', 'is_active', 'requires_approval'];

    protected $casts = ['capacity' => 'integer', 'slot_minutes' => 'integer', 'is_active' => 'boolean', 'requires_approval' => 'boolean'];
}
