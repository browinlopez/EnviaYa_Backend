<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $complex_id
 * @property string $code
 * @property string|null $name
 * @property bool $is_active
 */
class ComplexTower extends Model
{
    protected $table = 'complex_towers';

    public $timestamps = false;

    protected $fillable = ['complex_id', 'code', 'name', 'is_active'];
}
