<?php

declare(strict_types=1);

namespace App\Models\Chat;

use App\Support\Pesos;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

// Lo pactado en la preorden, en la unidad de la tarjeta: de aquí sale lo que se paga.
/**
 * @property int $id
 * @property int $preorder_id
 * @property int|null $product_id
 * @property string $product_name
 * @property string $quantity
 * @property string $unit_price
 * @property string|null $requested_by_unit
 * @property string|null $agreed_amount
 * @property int|null $position
 * @property Carbon|null $removed_at
 * @property int|null $removed_by
 * @property Carbon|null $weighed_at
 * @property int|null $weighed_by
 * @property string|null $weighed_qty
 */
class LineaDePreorden extends Model
{
    protected $table = 'preorder_items';

    public $timestamps = false;

    protected $fillable = [
        'preorder_id', 'product_id', 'product_name', 'quantity', 'unit_price', 'requested_by_unit', 'agreed_amount',
        'position', 'removed_at', 'removed_by', 'weighed_at', 'weighed_by', 'weighed_qty',
    ];

    protected $casts = ['removed_at' => 'datetime', 'weighed_at' => 'datetime'];

    // Al peso manda el importe pactado; al 100 como lo cobra el pedido (`EconomiaDelPedido`).
    public function importe(): float
    {
        return (float) ($this->agreed_amount !== null
            ? Pesos::alCien((float) $this->agreed_amount)
            : Pesos::linea((float) $this->unit_price, (float) $this->quantity));
    }
}
