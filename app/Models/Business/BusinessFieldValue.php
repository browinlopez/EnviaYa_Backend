<?php

declare(strict_types=1);

namespace App\Models\Business;

use Illuminate\Database\Eloquent\Model;

/**
 * El valor de un campo a medida para un negocio concreto. Se guarda como texto;
 * quien lo lee lo reinterpreta según el data_type del campo (número, sí/no,
 * opción).
 *
 * @property int $id
 * @property int $business_id
 * @property int $field_id
 * @property string|null $value
 */
class BusinessFieldValue extends Model
{
    protected $table = 'business_field_values';

    protected $fillable = [
        'business_id',
        'field_id',
        'value',
    ];
}
