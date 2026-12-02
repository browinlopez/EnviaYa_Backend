<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $complex_id
 * @property int $tower_id
 * @property string $unit_code
 * @property bool $is_active
 * @property-read ComplexTower|null $tower
 */
class ComplexUnit extends Model
{
    protected $table = 'complex_units';

    public $timestamps = false;

    protected $fillable = ['complex_id', 'tower_id', 'unit_code', 'is_active'];

    /** @return BelongsTo<ComplexTower, $this> */
    public function tower(): BelongsTo
    {
        return $this->belongsTo(ComplexTower::class, 'tower_id');
    }
}
