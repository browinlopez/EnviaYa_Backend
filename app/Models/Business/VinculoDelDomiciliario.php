<?php

declare(strict_types=1);

namespace App\Models\Business;

use App\Models\Concerns\NombresDeAntes;
use Illuminate\Database\Eloquent\Relations\Pivot;

// `business_couriers` en la V3; el `pivot` sigue con los nombres de `business_domiciliary`.
class VinculoDelDomiciliario extends Pivot
{
    use NombresDeAntes;

    protected $table = 'business_couriers';

    public $timestamps = false;

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'busines_id' => ['business_id', 'int'],
        'domiciliary_id' => ['courier_id', 'int'],
        'state' => ['status', 'int'],
    ];
}
