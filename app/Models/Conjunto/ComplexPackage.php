<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;

// Un paquete que espera en la portería hasta que alguien del apartamento lo recoge.
class ComplexPackage extends Model
{
    public const EN_PORTERIA = 'en_porteria';

    public const ENTREGADO = 'entregado';

    public const DEVUELTO = 'devuelto';

    protected $table = 'complex_packages';

    protected $fillable = [
        'complex_id', 'complex_unit_id', 'carrier', 'description', 'status', 'notified_count',
        'received_by', 'received_at', 'delivered_by', 'delivered_to', 'delivered_at',
    ];

    protected $casts = [
        'received_at' => 'datetime', 'delivered_at' => 'datetime', 'notified_count' => 'integer',
    ];
}
