<?php

declare(strict_types=1);

namespace App\Models\Chat;

use Illuminate\Database\Eloquent\Model;

// Lo pactado en la preorden, en la unidad de la tarjeta: de aquí sale el precio al pagar.
/**
 * @property int $id
 * @property int $preorder_id
 * @property int|null $product_id
 * @property string $product_name
 * @property string $quantity
 * @property string $unit_price
 */
class LineaDePreorden extends Model
{
    protected $table = 'preorder_items';

    public $timestamps = false;

    protected $fillable = ['preorder_id', 'product_id', 'product_name', 'quantity', 'unit_price'];
}
