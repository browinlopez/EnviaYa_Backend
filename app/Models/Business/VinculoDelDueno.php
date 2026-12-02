<?php

declare(strict_types=1);

namespace App\Models\Business;

use App\Models\Concerns\NombresDeAntes;
use Illuminate\Database\Eloquent\Relations\Pivot;

// `business_owners` en la V3; el `pivot` de la API sigue diciendo `busines_id` y `state`.
class VinculoDelDueno extends Pivot
{
    use NombresDeAntes;

    protected $table = 'business_owners';

    public $timestamps = false;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'busines_id' => ['business_id', 'int'],
        'state' => ['status', 'int'],
    ];
}
