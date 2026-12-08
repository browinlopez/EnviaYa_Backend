<?php

declare(strict_types=1);

namespace App\Models\Order;

use App\Models\Concerns\NombresDeAntes;
use App\Models\Domiciliary;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Una posición del domiciliario (`courier_location_history`); la API sigue con los nombres viejos.
/**
 * @property int $id
 * @property int $courier_id
 * @property int|null $sale_id
 * @property string|null $latitude
 * @property string|null $longitude
 * @property int $status
 * @property Carbon|null $created_at
 * @property-read int $geolocation_id
 * @property int $domiciliary_id
 * @property int|null $orderSales_id
 * @property int $state
 */
class OrderGeolocation extends Model
{
    use NombresDeAntes;

    protected $table = 'courier_location_history';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'geolocation_id' => ['id', 'int'],
        'domiciliary_id' => ['courier_id', 'int'],
        'orderSales_id' => ['sale_id', 'int'],
        'state' => ['status', 'int'],
    ];

    protected $fillable = ['domiciliary_id', 'orderSales_id', 'latitude', 'longitude', 'state'];

    /** @return BelongsTo<Domiciliary, $this> */
    public function domiciliary(): BelongsTo
    {
        return $this->belongsTo(Domiciliary::class, 'courier_id');
    }

    /** @return BelongsTo<OrdersSales, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(OrdersSales::class, 'sale_id');
    }
}
