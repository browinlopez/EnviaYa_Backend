<?php

declare(strict_types=1);

namespace App\Models\Business;

use Illuminate\Database\Eloquent\Model;

// Se guarda como texto porque el tipo varía por campo; quien lo lee lo interpreta por data_type.
/**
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
