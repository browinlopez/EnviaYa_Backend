<?php

declare(strict_types=1);

namespace App\Models\Business;

use Illuminate\Database\Eloquent\Model;

/**
 * Un campo a medida que un tipo de negocio (business_categories) pide a sus
 * tiendas: "Mesas" en Restaurante, "Factura electrónica" en Tienda, etc.
 *
 * data_type: text | number | boolean | select. Para 'select', `options` lleva
 * las opciones del desplegable.
 *
 * @property int $id
 * @property int $business_category_id
 * @property string $name
 * @property string $data_type
 * @property array|null $options
 * @property bool $required
 * @property int $position
 */
class BusinessCategoryField extends Model
{
    protected $table = 'business_category_fields';

    protected $fillable = [
        'business_category_id',
        'name',
        'data_type',
        'options',
        'required',
        'position',
    ];

    protected $casts = [
        'options' => 'array',
        'required' => 'boolean',
        'position' => 'integer',
    ];
}
