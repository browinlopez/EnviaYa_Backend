<?php

declare(strict_types=1);

namespace App\Models\Order;

use Illuminate\Database\Eloquent\Model;

// La copia de la dirección al pedir: si la persona la cambia, el pedido no se mueve.
/**
 * @property int $id
 * @property int $sale_id
 * @property int|null $user_address_id
 * @property string $address_line
 * @property string|null $municipality_name
 * @property string|null $tower
 * @property string|null $apartment
 * @property string|null $latitude
 * @property string|null $longitude
 */
class DireccionDeLaVenta extends Model
{
    protected $table = 'sale_addresses';

    public $timestamps = false;

    protected $fillable = [
        'sale_id', 'user_address_id', 'address_line', 'municipality_name', 'complex_name', 'tower', 'apartment',
        'latitude', 'longitude', 'recipient_name', 'recipient_phone',
    ];
}
