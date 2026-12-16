<?php

declare(strict_types=1);

namespace App\Models\Business;

use Illuminate\Database\Eloquent\Model;

// La definición vive en el tipo de negocio para que todas sus tiendas pidan los mismos campos.
/**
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
