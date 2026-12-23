<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;

// Reserva de una zona a nombre de un apartamento; el cruce lo frena la base (guard_area_booking).
class ComplexAreaBooking extends Model
{
    public const CONFIRMADA = 'confirmada';

    public const CANCELADA = 'cancelada';

    protected $table = 'complex_area_bookings';

    protected $fillable = [
        'complex_area_id', 'complex_id', 'complex_unit_id', 'starts_at', 'ends_at', 'status', 'note',
        'created_by', 'cancelled_by', 'cancelled_at',
    ];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'cancelled_at' => 'datetime'];
}
